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

namespace kuiper\swoole\concurrency;

use kuiper\swoole\RunsInCoroutine;
use kuiper\swoole\coroutine\Coroutine;
use PHPUnit\Framework\TestCase;

/**
 * CoroutineAwareLock：协程感知混合锁的语义回归.
 *
 * 背景（产品死锁修复）：原线程级 SwooleLock 在协程内持锁让出（临界区内
 * 的 IO/sleep）会冻结整个 worker 线程——其他协程的 lock() 永久阻塞。
 * 本类验证混合锁的关键语义：协程内持锁期间让出后，等待协程能被唤醒
 * （而非冻结线程）、唤醒顺序 FIFO 公平、trylock 非阻塞。
 *
 * 争用类用例（持锁让出/等待唤醒）依赖子协程与时序让出，且 sleep 子协程
 * 在 Swoole < 6.2.6 上会触发进程退出段错误（上游 bug，与
 * SingleConnectionPoolConcurrencyTest 的 E1 守卫同款）——仅协程形态且
 * Swoole >= 6.2.6 执行。往返/契约类用例无让出点，形态自适应两形态都跑。
 */
class CoroutineAwareLockTest extends TestCase
{
    use RunsInCoroutine;

    /**
     * 争用类用例的前置守卫：需要协程形态 + 无退出段错误上游 bug 的版本.
     */
    private function requireCoroutineContentionSupport(): void
    {
        if (!Coroutine::isEnabled()) {
            $this->markTestSkipped('并发争用语义依赖子协程与时序让出，非协程形态断言不成立');
        }
        if (version_compare(\SWOOLE_VERSION, '6.2.6', '<')) {
            $this->markTestSkipped('Swoole < 6.2.6 segfaults on exit when child coroutines yield/sleep (upstream bug)');
        }
    }

    private function isTrylockAvailable(): bool
    {
        return extension_loaded('swoole') && method_exists(\Swoole\Lock::class, 'trylock');
    }

    /**
     * @requires extension swoole
     */
    public function testImplementsLockInterface(): void
    {
        $this->assertInstanceOf(LockInterface::class, new CoroutineAwareLock());
    }

    /**
     * @requires extension swoole
     */
    public function testLockUnlockRoundtrip(): void
    {
        // Swoole 禁区：协程内不能再嵌套 Coroutine\run()。协程形态直接执行
        // （走 Channel 信号量路径），普通形态新起协程（内部转发 SwooleLock）
        $this->runInCoroutine(function (): void {
            $lock = new CoroutineAwareLock();

            $this->assertTrue($lock->lock());
            $this->assertTrue($lock->unlock());

            // 释放后可再次获取（信号量已复位）
            $this->assertTrue($lock->lock());
            $this->assertTrue($lock->unlock());
        });
    }

    /**
     * @requires extension swoole
     */
    public function testIndependentLockInstancesDoNotBlockEachOther(): void
    {
        $this->runInCoroutine(function (): void {
            $lock1 = new CoroutineAwareLock();
            $lock2 = new CoroutineAwareLock();

            $this->assertTrue($lock1->lock());
            $this->assertTrue($lock2->lock());

            $this->assertTrue($lock1->unlock());
            $this->assertTrue($lock2->unlock());
        });
    }

    /**
     * 同协程内 trylock 基础语义：未持锁 true、持锁 false、释放后 true.
     *
     * @requires extension swoole
     */
    public function testTrylockBasicSemantics(): void
    {
        $this->runInCoroutine(function (): void {
            $lock = new CoroutineAwareLock();

            $this->assertTrue($lock->trylock(), '未持锁时 trylock 应成功');
            $this->assertFalse($lock->trylock(), '持锁时 trylock 应失败（非阻塞）');
            $this->assertTrue($lock->unlock());
            $this->assertTrue($lock->trylock(), '释放后 trylock 应成功');
            $this->assertTrue($lock->unlock());
        });
    }

    /**
     * 核心回归：持锁协程让出后，等待协程被唤醒而非冻结线程.
     *
     * 若锁实现退化为线程级阻塞（原缺陷），协程 B 的 lock() 会冻结整个
     * worker，本用例进程挂死（CI 超时暴露）；协程安全实现下 B 挂起等待、
     * A unlock 后被唤醒，序列断言完整通过。
     *
     * @requires extension swoole
     */
    public function testLockHeldAcrossYieldDoesNotFreezeOtherCoroutine(): void
    {
        $this->requireCoroutineContentionSupport();

        $order = [];
        // record() 内只有内存操作、无让出点，单线程协程调度不会在写入
        // 中途切换协程，append 顺序即真实调用顺序
        $record = static function (string $step) use (&$order): void {
            $order[] = $step;
        };

        $lock = new CoroutineAwareLock();

        \Swoole\Coroutine::create(function () use ($lock, $record): void {
            $lock->lock();
            $record('locked-A');
            // 持锁让出点：其他协程此时 lock() 必须挂起等待而非冻结线程
            \Swoole\Coroutine::sleep(0.02);
            $lock->unlock();
            $record('unlocked-A');
        });

        \Swoole\Coroutine::create(function () use ($lock, $record): void {
            \Swoole\Coroutine::sleep(0.005); // 确保 A 先持锁
            $lock->lock();
            $record('locked-B');
            $lock->unlock();
            $record('unlocked-B');
        });

        // 等待两个协程走完
        \Swoole\Coroutine::sleep(0.2);

        // 锁语义约束（不绑定唤醒调度细节——pop 唤醒可能是同步交接
        // 也可能是就绪队列调度，unlocked-A 与 locked-B 的相对顺序
        // 随实现而异，两者都是正确行为）：
        $this->assertCount(4, $order, '四个阶段各发生一次');
        $this->assertContains('locked-A', $order);
        $this->assertContains('unlocked-A', $order);
        $this->assertContains('locked-B', $order, 'B 应被唤醒完成加锁（若退化为线程锁此处冻结进程）');
        $this->assertContains('unlocked-B', $order);
        $this->assertSame('locked-A', $order[0], 'A 应最先持锁');
        $this->assertGreaterThan(
            0,
            array_search('locked-B', $order, true),
            'B 在 A 持锁并让出期间不得最先获得锁（互斥）'
        );
        $this->assertGreaterThan(
            array_search('locked-B', $order, true),
            array_search('unlocked-B', $order, true),
            'B 自己的加锁先于释放'
        );
    }

    /**
     * 公平性：多个等待协程按排队顺序（FIFO）唤醒.
     *
     * B 在 C 之前入队（C 的 sleep 保证顺序由创建时序决定，不依赖唤醒速度），
     * A 释放后 B 必须先于 C 获得锁.
     *
     * @requires extension swoole
     */
    public function testWaitsAreWokenInFifoOrder(): void
    {
        $this->requireCoroutineContentionSupport();

        $order = [];
        $record = static function (string $step) use (&$order): void {
            $order[] = $step;
        };

        $lock = new CoroutineAwareLock();
        $lock->lock(); // 主协程持锁

        \Swoole\Coroutine::create(function () use ($lock, $record): void {
            $lock->lock();
            $record('locked-B');
            $lock->unlock();
        });

        \Swoole\Coroutine::create(function () use ($lock, $record): void {
            \Swoole\Coroutine::sleep(0.02); // 保证 B 先入队
            $lock->lock();
            $record('locked-C');
            $lock->unlock();
        });

        \Swoole\Coroutine::sleep(0.01); // 确保 B 已在等待队列
        $lock->unlock();

        // 等待 B、C 依次完成
        \Swoole\Coroutine::sleep(0.2);

        $this->assertSame(
            ['locked-B', 'locked-C'],
            $order,
            '等待协程应按 FIFO 顺序唤醒（先排队者先获锁）'
        );
    }

    /**
     * 跨协程 trylock：他人持锁（含持锁让出期间）trylock 必须非阻塞失败.
     *
     * @requires extension swoole
     */
    public function testTrylockIsNonBlockingWhileOtherCoroutineHolds(): void
    {
        $this->requireCoroutineContentionSupport();

        $lock = new CoroutineAwareLock();
        $lock->lock(); // 主协程持锁

        $observer = new \Swoole\Atomic(-1);
        \Swoole\Coroutine::create(function () use ($lock, $observer): void {
            \Swoole\Coroutine::sleep(0.01);
            // 主协程此刻仍持锁（尚未 unlock）——trylock 必须立即 false
            // 而非挂起等待；若挂起，后续主协程的断言时序即被破坏
            $observer->set($lock->trylock() ? 1 : 0);
        });

        \Swoole\Coroutine::sleep(0.05);
        $this->assertSame(0, $observer->get(), '他人持锁期间 trylock 应非阻塞返回 false');

        $lock->unlock();
        \Swoole\Coroutine::sleep(0.02);
        $this->assertTrue($lock->trylock(), '释放后 trylock 应成功');
        $this->assertTrue($lock->unlock());
    }

    /**
     * 非协程路径（线程级 SwooleLock 转发）的 trylock：仅部分 Swoole 版本
     * 提供 \Swoole\Lock::trylock，能力缺失时跳过（与 LockTest 守卫一致）.
     *
     * @requires extension swoole
     */
    public function testTrylockThreadPath(): void
    {
        if (Coroutine::isEnabled()) {
            $this->markTestSkipped('协程形态走 Channel 路径，见 testTrylockBasicSemantics');
        }
        if (!$this->isTrylockAvailable()) {
            $this->markTestSkipped('Swoole\\Lock::trylock() is not available in this Swoole version');
        }

        $lock = new CoroutineAwareLock();

        $this->assertTrue($lock->trylock());
        $this->assertFalse($lock->trylock());
        $this->assertTrue($lock->unlock());
        $this->assertTrue($lock->trylock());
        $this->assertTrue($lock->unlock());
    }
}
