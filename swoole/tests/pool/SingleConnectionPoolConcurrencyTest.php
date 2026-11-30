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
 * @requires extension swoole
 *
 * @group coroutine
 */
class SingleConnectionPoolConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!Coroutine::isEnabled()) {
            $this->markTestSkipped('Coroutine is not enabled');
        }
    }

    public function testConcurrentConnectionCreation(): void
    {
        $connectionCount = 0;
        $lock = new \Swoole\Lock(SWOOLE_MUTEX);

        $factory = function ($id) use (&$connectionCount, $lock) {
            $lock->lock();
            ++$connectionCount;
            $lock->unlock();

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
        $this->assertEquals(1, $connectionCount, 'Should only create one connection despite concurrent access');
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

        // 额外验证：同一个池多次获取连接，ID 会递增
        $firstPool = $pools[0];
        $conn1 = $firstPool->take();
        $this->assertEquals(2, $conn1->id, 'Second connection from same pool should have ID 2');
    }

    public function testDoubleCheckedLocking(): void
    {
        $callCount = 0;
        $lock = new \Swoole\Lock(SWOOLE_MUTEX);

        $factory = function ($id) use (&$callCount, $lock) {
            $lock->lock();
            ++$callCount;
            $lock->unlock();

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
        $this->assertEquals(1, $callCount, 'Factory should only be called once due to double-checked locking');
    }

    public function testAgedConnectionReplacement(): void
    {
        $factory = function ($id) {
            return new \stdClass();
        };

        $config = new PoolConfig([
            'aged_timeout' => 1, // 1秒老化
        ]);
        $pool = new SingleConnectionPool('test', $factory, $config);

        // 获取连接
        $conn1 = $pool->take();
        $id1 = $conn1->id;

        // 等待连接老化
        \Swoole\Coroutine::sleep(1.1);

        // 获取新连接,应该替换老化的连接
        $conn2 = $pool->take();
        $id2 = $conn2->id;

        $this->assertNotEquals($id1, $id2, 'Aged connection should be replaced with new one');
    }

    public function testConcurrentAccessWithMutex(): void
    {
        $maxConcurrent = 0;
        $currentConcurrent = 0;
        $lock = new \Swoole\Lock(SWOOLE_MUTEX);

        $factory = function ($id) use (&$currentConcurrent, &$maxConcurrent, $lock) {
            $lock->lock();
            ++$currentConcurrent;
            if ($currentConcurrent > $maxConcurrent) {
                $maxConcurrent = $currentConcurrent;
            }
            $lock->unlock();

            // 模拟连接创建时间
            \Swoole\Coroutine::sleep(0.01);

            $lock->lock();
            --$currentConcurrent;
            $lock->unlock();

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
        $this->assertEquals(1, $maxConcurrent, 'Mutex should prevent concurrent connection creation');
    }
}
