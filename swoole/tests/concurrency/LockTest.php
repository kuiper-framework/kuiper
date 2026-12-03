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

use kuiper\swoole\coroutine\Coroutine;
use PHPUnit\Framework\TestCase;

class LockTest extends TestCase
{
    /**
     * Check if Swoole\Lock supports trylock() method
     */
    private function isTrylockAvailable(): bool
    {
        return extension_loaded('swoole') && method_exists(\Swoole\Lock::class, 'trylock');
    }

    // FallbackLock 测试

    public function testFallbackLockLock(): void
    {
        $lock = new FallbackLock();

        $result = $lock->lock();

        $this->assertTrue($result);
    }

    public function testFallbackLockUnlock(): void
    {
        $lock = new FallbackLock();

        $lock->lock();
        $result = $lock->unlock();

        $this->assertTrue($result);
    }

    public function testFallbackLockTrylockWhenUnlocked(): void
    {
        $lock = new FallbackLock();

        $result = $lock->trylock();

        $this->assertTrue($result);
    }

    public function testFallbackLockTrylockWhenLocked(): void
    {
        $lock = new FallbackLock();

        $lock->lock();
        $result = $lock->trylock();

        // FallbackLock 在单线程环境下，trylock 返回 false 如果已经锁定
        $this->assertFalse($result);
    }

    public function testFallbackLockLockUnlockSequence(): void
    {
        $lock = new FallbackLock();

        $lock->lock();
        $this->assertTrue($lock->unlock());

        $lock->lock();
        $this->assertTrue($lock->unlock());
    }

    public function testFallbackLockMultipleLockCalls(): void
    {
        $lock = new FallbackLock();

        // 多次 lock 调用
        $lock->lock();
        $lock->lock();
        $lock->lock();

        // 多次 unlock 调用
        $this->assertTrue($lock->unlock());
        $this->assertTrue($lock->unlock());
        $this->assertTrue($lock->unlock());
    }

    public function testFallbackLockUnlockWithoutLock(): void
    {
        $lock = new FallbackLock();

        // 未 lock 就 unlock
        $result = $lock->unlock();

        $this->assertTrue($result);
    }

    public function testFallbackLockMultipleTrylockAfterLock(): void
    {
        $lock = new FallbackLock();

        $lock->lock();

        // 多次 trylock
        $result1 = $lock->trylock();
        $result2 = $lock->trylock();

        $this->assertFalse($result1);
        $this->assertFalse($result2);

        // unlock 后应该可以再次 trylock
        $lock->unlock();
        $this->assertTrue($lock->trylock());
    }

    public function testFallbackLockStateTracking(): void
    {
        $lock = new FallbackLock();

        // 初始状态：未锁定
        $this->assertTrue($lock->trylock());

        // lock 后状态：锁定
        $this->assertFalse($lock->trylock());

        // unlock 后状态：未锁定
        $lock->unlock();
        $this->assertTrue($lock->trylock());
    }

    public function testFallbackLockAlternatingLockUnlock(): void
    {
        $lock = new FallbackLock();

        for ($i = 0; $i < 10; ++$i) {
            $this->assertTrue($lock->lock());
            $this->assertTrue($lock->unlock());
        }
    }

    public function testFallbackLockLockReturnsTrue(): void
    {
        $lock = new FallbackLock();

        $result = $lock->lock();

        $this->assertTrue($result);
    }

    public function testFallbackLockUnlockReturnsTrue(): void
    {
        $lock = new FallbackLock();

        $lock->lock();
        $result = $lock->unlock();

        $this->assertTrue($result);
    }

    /**
     * @requires extension swoole
     */
    public function testSwooleLockLock(): void
    {
        $lock = new SwooleLock();

        $result = $lock->lock();

        $this->assertTrue($result);
    }

    /**
     * @requires extension swoole
     */
    public function testSwooleLockUnlock(): void
    {
        $lock = new SwooleLock();

        $lock->lock();
        $result = $lock->unlock();

        $this->assertTrue($result);
    }

    /**
     * @requires extension swoole
     */
    public function testSwooleLockTrylock(): void
    {
        if (!$this->isTrylockAvailable()) {
            $this->markTestSkipped('Swoole\\Lock::trylock() is not available in this Swoole version');
        }

        $lock = new SwooleLock();

        $result = $lock->trylock();

        $this->assertTrue($result);

        // unlock 后再试
        $lock->unlock();
        $this->assertTrue($lock->trylock());
    }

    /**
     * @requires extension swoole
     */
    public function testSwooleLockTrylockWhenLocked(): void
    {
        if (!$this->isTrylockAvailable()) {
            $this->markTestSkipped('Swoole\\Lock::trylock() is not available in this Swoole version');
        }

        $lock = new SwooleLock();

        $lock->lock();

        // 在同一个协程中，已锁定的互斥锁 trylock 应该返回 false
        $result = $lock->trylock();

        $this->assertFalse($result);
    }

    /**
     * @requires extension swoole
     */
    public function testSwooleLockLockUnlockSequence(): void
    {
        $lock = new SwooleLock();

        $lock->lock();
        $this->assertTrue($lock->unlock());

        $lock->lock();
        $this->assertTrue($lock->unlock());
    }

    /**
     * @requires extension swoole
     */
    public function testSwooleLockMultipleOperations(): void
    {
        $lock = new SwooleLock();

        for ($i = 0; $i < 100; ++$i) {
            $this->assertTrue($lock->lock());
            $this->assertTrue($lock->unlock());
        }
    }

    /**
     * @requires extension swoole
     */
    public function testSwooleLockInterfaceContract(): void
    {
        $lock = new SwooleLock();

        $this->assertInstanceOf(LockInterface::class, $lock);
    }

    public function testFallbackLockInterfaceContract(): void
    {
        $lock = new FallbackLock();

        $this->assertInstanceOf(LockInterface::class, $lock);
    }

    /**
     * @requires extension swoole
     */
    public function testSwooleLockInCoroutine(): void
    {
        if (!$this->isTrylockAvailable()) {
            $this->markTestSkipped('Swoole\\Lock::trylock() is not available in this Swoole version');
        }

        // Swoole 禁区：协程内不能再嵌套 Coroutine\run()（Fatal Unable to call
        // Event::wait()）。协程形态下整个 PHPUnit 已在协程内，直接执行回调
        $this->runInCoroutine(function () {
            $lock = new SwooleLock();

            $this->assertTrue($lock->lock());
            $this->assertTrue($lock->unlock());
            $this->assertTrue($lock->trylock());
        });
    }

    /**
     * 协程内执行回调：协程形态（tests/run-with-coroutine.php）下已在协程内，
     * 直接执行；仅普通形态新起协程.
     */
    private function runInCoroutine(callable $callback): void
    {
        if (Coroutine::isEnabled()) {
            $callback();

            return;
        }

        \Swoole\Coroutine\run($callback);
    }

    /**
     * @requires extension swoole
     */
    public function testSwooleLockBehaviorInSingleThread(): void
    {
        if (!$this->isTrylockAvailable()) {
            $this->markTestSkipped('Swoole\\Lock::trylock() is not available in this Swoole version');
        }

        $lock = new SwooleLock();

        // 单线程环境下测试基本功能
        $this->assertTrue($lock->trylock());
        $this->assertTrue($lock->unlock());

        $this->assertTrue($lock->lock());
        $this->assertTrue($lock->unlock());
    }

    public function testFallbackLockIsStateBased(): void
    {
        // FallbackLock 基于状态，不是真正的锁
        $lock = new FallbackLock();

        $lock->lock();
        $lock2 = new FallbackLock();

        // 不同的锁实例，状态独立
        $this->assertTrue($lock2->trylock());
        $this->assertFalse($lock->trylock());
    }

    /**
     * @requires extension swoole
     */
    public function testSwooleLockWithMultipleInstances(): void
    {
        // SwooleLock 是真正的互斥锁
        $lock1 = new SwooleLock();
        $lock2 = new SwooleLock();

        // 不同的锁实例，独立工作
        $this->assertTrue($lock1->lock());
        $this->assertTrue($lock2->lock());

        $this->assertTrue($lock1->unlock());
        $this->assertTrue($lock2->unlock());
    }
}
