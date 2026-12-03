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

class ConcurrencyFactoryTest extends TestCase
{
    public function testCreateCounterWithoutSwoole(): void
    {
        if (extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is loaded');
        }

        $counter = ConcurrencyFactory::createCounter();

        $this->assertInstanceOf(FallbackCounter::class, $counter);
        $this->assertInstanceOf(CounterInterface::class, $counter);
    }

    /**
     * @requires extension swoole
     */
    public function testCreateCounterWithSwoole(): void
    {
        $counter = ConcurrencyFactory::createCounter();

        $this->assertInstanceOf(SwooleCounter::class, $counter);
        $this->assertInstanceOf(CounterInterface::class, $counter);
    }

    public function testCreateLockWithoutSwoole(): void
    {
        if (extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is loaded');
        }

        $lock = ConcurrencyFactory::createLock();

        $this->assertInstanceOf(FallbackLock::class, $lock);
        $this->assertInstanceOf(LockInterface::class, $lock);
    }

    /**
     * @requires extension swoole
     */
    public function testCreateLockWithSwoole(): void
    {
        $lock = ConcurrencyFactory::createLock();

        $this->assertInstanceOf(SwooleLock::class, $lock);
        $this->assertInstanceOf(LockInterface::class, $lock);
    }

    public function testCreateCounterWithInitialValue(): void
    {
        if (extension_loaded('swoole')) {
            $counter = ConcurrencyFactory::createCounter(10);

            $this->assertInstanceOf(SwooleCounter::class, $counter);
            $this->assertEquals(10, $counter->get());
        } else {
            $counter = ConcurrencyFactory::createCounter(10);

            $this->assertInstanceOf(FallbackCounter::class, $counter);
            $this->assertEquals(10, $counter->get());
        }
    }

    /**
     * @requires extension swoole
     */
    public function testCreateCounterWithSwooleAndInitialValue(): void
    {
        $counter = ConcurrencyFactory::createCounter(42);

        $this->assertInstanceOf(SwooleCounter::class, $counter);
        $this->assertEquals(42, $counter->get());

        $counter->add(10);
        $this->assertEquals(52, $counter->get());
    }

    /**
     * @requires extension swoole
     */
    public function testCreateLockWithSwooleWorks(): void
    {
        $lock = ConcurrencyFactory::createLock();

        $this->assertInstanceOf(SwooleLock::class, $lock);

        $this->assertTrue($lock->lock());
        $this->assertTrue($lock->unlock());
    }

    /**
     * @requires extension swoole
     */
    public function testFactoryCreatesMultipleIndependentCounters(): void
    {
        $counter1 = ConcurrencyFactory::createCounter(10);
        $counter2 = ConcurrencyFactory::createCounter(20);

        $this->assertInstanceOf(SwooleCounter::class, $counter1);
        $this->assertInstanceOf(SwooleCounter::class, $counter2);

        $counter1->add(5);
        $counter2->add(10);

        $this->assertEquals(15, $counter1->get());
        $this->assertEquals(30, $counter2->get());
    }

    /**
     * @requires extension swoole
     */
    public function testFactoryCreatesMultipleIndependentLocks(): void
    {
        $lock1 = ConcurrencyFactory::createLock();
        $lock2 = ConcurrencyFactory::createLock();

        $this->assertInstanceOf(SwooleLock::class, $lock1);
        $this->assertInstanceOf(SwooleLock::class, $lock2);

        // 不同的锁实例应该独立工作
        $this->assertTrue($lock1->lock());
        $this->assertTrue($lock2->lock());

        $this->assertTrue($lock1->unlock());
        $this->assertTrue($lock2->unlock());
    }

    public function testFactoryCreatesMultipleIndependentFallbackCounters(): void
    {
        if (extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is loaded');
        }

        $counter1 = ConcurrencyFactory::createCounter(10);
        $counter2 = ConcurrencyFactory::createCounter(20);

        $this->assertInstanceOf(FallbackCounter::class, $counter1);
        $this->assertInstanceOf(FallbackCounter::class, $counter2);

        $counter1->add(5);
        $counter2->add(10);

        $this->assertEquals(15, $counter1->get());
        $this->assertEquals(30, $counter2->get());
    }

    public function testFactoryCreatesMultipleIndependentFallbackLocks(): void
    {
        if (extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is loaded');
        }

        $lock1 = ConcurrencyFactory::createLock();
        $lock2 = ConcurrencyFactory::createLock();

        $this->assertInstanceOf(FallbackLock::class, $lock1);
        $this->assertInstanceOf(FallbackLock::class, $lock2);

        // FallbackLock 是基于状态的，每个实例独立
        $this->assertTrue($lock1->lock());
        $this->assertTrue($lock2->lock());
    }

    /**
     * @requires extension swoole
     */
    public function testCreateCounterWithNegativeInitialValue(): void
    {
        $counter = ConcurrencyFactory::createCounter(-10);

        // Swoole\Atomic 不支持负数，会转换为无符号整数
        // -10 在无符号 32 位整数中表示为 4294967286
        $this->assertEquals(4294967286, $counter->get());

        $counter->add(20);
        // 加法会回绕：4294967286 + 20 = 4294967306，但会溢出回绕到 10
        $this->assertEquals(10, $counter->get());
    }

    /**
     * @requires extension swoole
     */
    public function testCreateCounterWithZeroInitialValue(): void
    {
        $counter = ConcurrencyFactory::createCounter(0);

        $this->assertEquals(0, $counter->get());

        $counter->add(100);
        $this->assertEquals(100, $counter->get());
    }

    /**
     * @requires extension swoole
     */
    public function testFactoryConsistencyAcrossMultipleCalls(): void
    {
        // 多次调用应该返回相同类型的实例
        $counters = [];
        for ($i = 0; $i < 10; ++$i) {
            $counters[] = ConcurrencyFactory::createCounter();
        }

        foreach ($counters as $counter) {
            $this->assertInstanceOf(SwooleCounter::class, $counter);
        }
    }

    /**
     * @requires extension swoole
     */
    public function testFactoryLockConsistencyAcrossMultipleCalls(): void
    {
        // 多次调用应该返回相同类型的实例
        $locks = [];
        for ($i = 0; $i < 10; ++$i) {
            $locks[] = ConcurrencyFactory::createLock();
        }

        foreach ($locks as $lock) {
            $this->assertInstanceOf(SwooleLock::class, $lock);
        }
    }

    /**
     * @requires extension swoole
     */
    public function testFactoryInCoroutineContext(): void
    {
        // Swoole 禁区：协程内不能再嵌套 Coroutine\run()（Fatal Unable to call
        // Event::wait()）。协程形态下整个 PHPUnit 已在协程内，直接执行回调
        $this->runInCoroutine(function () {
            $counter = ConcurrencyFactory::createCounter(5);
            $lock = ConcurrencyFactory::createLock();

            $this->assertInstanceOf(SwooleCounter::class, $counter);
            $this->assertInstanceOf(SwooleLock::class, $lock);

            $counter->add(10);
            $this->assertEquals(15, $counter->get());

            $this->assertTrue($lock->lock());
            $this->assertTrue($lock->unlock());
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
    public function testFactoryWithLargeInitialValue(): void
    {
        $largeValue = 1000000;
        $counter = ConcurrencyFactory::createCounter($largeValue);

        $this->assertEquals($largeValue, $counter->get());
    }
}
