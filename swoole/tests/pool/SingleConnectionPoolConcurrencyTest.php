<?php

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace kuiper\swoole\pool;

use kuiper\swoole\coroutine\Coroutine;
use PHPUnit\Framework\TestCase;

/**
 * SingleConnectionPool 并发语义（双检锁、ID 独立性、老化替换）.
 *
 * @requires extension swoole
 *
 * @group coroutine
 */
class SingleConnectionPoolConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // 本类验证的并发语义（双检锁、ID 独立性、老化替换）依赖子协程与
        // 时序让出：非协程环境下 take() 是同步路径，不存在并发窗口，用例
        // 断言不成立——仅在协程形态（tests/run-with-coroutine.php）运行
        if (!Coroutine::isEnabled()) {
            $this->markTestSkipped('Coroutine is not enabled');
        }
        // Swoole 6.2.x < 6.2.6 上游 bug：Coroutine\run 内创建过让出/睡眠的
        // 子协程后，进程退出（或后续 timer sleep）必 segfault。最小复现仅裸
        // Swoole：run(function () { Coroutine::create(function () {
        // usleep(50000); }); Coroutine::sleep(0.2); }) → exit 139（本机
        // SWOOLE_VERSION=6.2.3 实测）。本类并发语义必须依赖子协程与时序让出，
        // 无法规避该路径，仅 < 6.2.6 跳过——版本条件本身即收窄
        if (version_compare(\SWOOLE_VERSION, '6.2.6', '<')) {
            $this->markTestSkipped('Swoole < 6.2.6 segfaults on exit when child coroutines yield/sleep (upstream bug)');
        }
    }

    public function testConcurrentConnectionCreation(): void
    {
        // 计数用 Swoole\Atomic：Swoole\Lock 是线程级原语，协程里 lock() 会
        // 阻塞整个 worker（跨 sleep 持锁时直接死锁），不适用于协程内统计
        $connectionCount = new \Swoole\Atomic(0);

        $factory = function ($id) use ($connectionCount) {
            $connectionCount->add(1);

            $conn = new \stdClass();
            $conn->id = $id;

            return $conn;
        };

        $config = new PoolConfig();
        $pool = new SingleConnectionPool('test', $factory, $config);

        // 使用协程并发获取连接
        \Swoole\Coroutine\batch([
            function () use ($pool) {
                $pool->take();
            },
            function () use ($pool) {
                $pool->take();
            },
            function () use ($pool) {
                $pool->take();
            },
            function () use ($pool) {
                $pool->take();
            },
            function () use ($pool) {
                $pool->take();
            },
        ]);

        // 应该只创建一个连接
        $this->assertEquals(1, $connectionCount->get(), 'Should only create one connection despite concurrent access');
    }

    public function testConnectionIdUniquenessAcrossPools(): void
    {
        $factory = function ($id) {
            $conn = new \stdClass();
            $conn->id = $id;

            return $conn;
        };

        $config = new PoolConfig();
        $pools = [];
        for ($i = 0; $i < 10; ++$i) {
            $pools[] = new SingleConnectionPool("pool-$i", $factory, $config);
        }

        $ids = [];
        foreach ($pools as $pool) {
            $conn = $pool->take();
            $ids[] = $conn->id;
        }

        // 每个池的 ID 都应该是 1（每个池独立计数）
        $this->assertEquals(array_fill(0, 10, 1), $ids, 'Each pool should have connection ID 1');

        // 额外验证：SingleConnectionPool 复用语义——未 release 时重复 take
        // 直接返回现有连接（不新建），ID 不变
        $firstPool = $pools[0];
        $conn1 = $firstPool->take();
        $this->assertSame($ids[0], $conn1->id, 'Second take should reuse the existing single connection');
    }

    public function testDoubleCheckedLocking(): void
    {
        // 计数用 Swoole\Atomic（Swoole\Lock 是线程级原语，协程内不可用）
        $callCount = new \Swoole\Atomic(0);

        $factory = function ($id) use ($callCount) {
            $callCount->add(1);

            return new \stdClass();
        };

        $config = new PoolConfig();
        $pool = new SingleConnectionPool('test', $factory, $config);

        // 第一个协程获取连接
        \Swoole\Coroutine::create(function () use ($pool) {
            $pool->take();
            // 持有连接一段时间
            \Swoole\Coroutine::sleep(0.1);
        });

        // 第二个协程等待并重试
        \Swoole\Coroutine::create(function () use ($pool) {
            \Swoole\Coroutine::sleep(0.05);
            $pool->take();
        });

        // 等待所有协程完成
        \Swoole\Coroutine::sleep(0.2);

        // 应该只调用一次工厂方法
        $this->assertEquals(1, $callCount->get(), 'Factory should only be called once due to double-checked locking');
    }

    public function testAgedConnectionReplacement(): void
    {
        $factory = function ($id) {
            $conn = new \stdClass();
            $conn->id = $id;

            return $conn;
        };

        $config = new PoolConfig([
            'aged_timeout' => 1, // 1秒老化
        ]);
        $pool = new SingleConnectionPool('test', $factory, $config);

        // 获取连接
        $conn1 = $pool->take();
        $id1 = $conn1->id;

        // 等待连接老化。老化判定用秒级 time()（createdAt + aged_timeout < time()），
        // sleep 必须跨过两个秒边界（> aged_timeout + 1s）才有稳定余量：
        // 1.1s 时若 createdAt 恰好落在秒边界附近，判定可能仍为 false（6.3.0 实测）
        \Swoole\Coroutine::sleep(2.05);

        // 获取新连接,应该替换老化的连接
        $conn2 = $pool->take();
        $id2 = $conn2->id;

        $this->assertNotEquals($id1, $id2, 'Aged connection should be replaced with new one');
    }

    public function testConcurrentAccessWithMutex(): void
    {
        // 死锁修复回归：池互斥锁已由线程级 SwooleLock 换为协程感知的
        // CoroutineAwareLock（ConcurrencyFactory::createLock）——协程内
        // 持锁期间工厂 sleep 让出后，其他协程的 lock() 挂起等待（Channel
        // 信号量）而非冻结 worker 线程，持锁协程完成后按 FIFO 唤醒等待者。
        // 本用例在旧实现下任何 Swoole 版本都挂死（修复前实测 6.3.0 挂死、
        // 6.2.x 被上方 segfault 守卫先一步跳过）。

        // 并发统计用 Swoole\Atomic：Swoole\Lock 是线程级原语，协程里 lock()
        // 会阻塞整个 worker——在协程内跨 sleep 持锁必然死锁（实测挂死）
        $currentConcurrent = new \Swoole\Atomic(0);
        $maxConcurrent = new \Swoole\Atomic(0);

        $factory = function ($id) use ($currentConcurrent, $maxConcurrent) {
            $current = $currentConcurrent->add(1);
            // CAS 更新最大值
            while (true) {
                $max = $maxConcurrent->get();
                if ($current <= $max) {
                    break;
                }
                if ($maxConcurrent->cmpset($max, $current)) {
                    break;
                }
            }

            // 模拟连接创建时间
            \Swoole\Coroutine::sleep(0.01);

            $currentConcurrent->sub(1);

            return new \stdClass();
        };

        $config = new PoolConfig();
        $pool = new SingleConnectionPool('test', $factory, $config);

        // 并发创建多个协程
        for ($i = 0; $i < 10; ++$i) {
            \Swoole\Coroutine::create(function () use ($pool) {
                $pool->take();
            });
        }

        // 等待所有协程完成
        \Swoole\Coroutine::sleep(0.2);

        // 最大并发数应该为 1 (互斥锁生效)
        $this->assertEquals(1, $maxConcurrent->get(), 'Mutex should prevent concurrent connection creation');
    }

    public function testConcurrentTakeAndDiscardContention(): void
    {
        // 多协程同时「取→用→还（discard）」争用同一池：修复后取还路径
        // 跨建连 IO 让出点并发交错，不得死锁、不得抛异常中断协程
        $factoryCalls = new \Swoole\Atomic(0);
        $completed = new \Swoole\Atomic(0);

        $factory = function ($id) use ($factoryCalls) {
            $factoryCalls->add(1);
            // 建连 IO 让出点：其他协程此时可能正在取/还路径上
            \Swoole\Coroutine::sleep(0.01);

            $conn = new \stdClass();
            $conn->id = $id;

            return $conn;
        };

        $config = new PoolConfig();
        $pool = new SingleConnectionPool('test', $factory, $config);

        for ($i = 0; $i < 8; ++$i) {
            \Swoole\Coroutine::create(function () use ($pool, $completed) {
                for ($j = 0; $j < 3; ++$j) {
                    $conn = $pool->take();
                    \Swoole\Coroutine::sleep(0.005); // 模拟使用中的 IO
                    // 偶数轮 discard（坏连接归还，迫使下次 take 重建）
                    if (0 === $j % 2) {
                        $pool->discard($conn);
                    }
                }
                $completed->add(1);
            });
        }

        // 8 协程 × 3 轮 × (建连 0.01 + 使用 0.005) 交错，串行上界 0.36s，
        // 等待余量充足；死锁时本 sleep 与全进程一起冻结（CI 超时暴露）
        \Swoole\Coroutine::sleep(2.0);

        $this->assertSame(8, $completed->get(), '所有争用协程应完成（无死锁、无异常中断）');
        $this->assertGreaterThanOrEqual(1, $factoryCalls->get(), '至少建连一次');
        $this->assertLessThanOrEqual(24, $factoryCalls->get(), '建连次数不超过 take 总次数');
    }
}
