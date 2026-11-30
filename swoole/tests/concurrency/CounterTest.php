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

use PHPUnit\Framework\TestCase;

class CounterTest extends TestCase
{
    // FallbackCounter 测试

    public function testFallbackCounterConstructWithDefaultValue(): void
    {
        $counter = new FallbackCounter();

        $this->assertEquals(0, $counter->get());
    }

    public function testFallbackCounterConstructWithInitialValue(): void
    {
        $counter = new FallbackCounter(10);

        $this->assertEquals(10, $counter->get());
    }

    public function testFallbackCounterAdd(): void
    {
        $counter = new FallbackCounter(5);

        $newValue = $counter->add(3);

        $this->assertEquals(8, $newValue);
        $this->assertEquals(8, $counter->get());
    }

    public function testFallbackCounterAddWithDefaultIncrement(): void
    {
        $counter = new FallbackCounter();

        $newValue = $counter->add();

        $this->assertEquals(1, $newValue);
        $this->assertEquals(1, $counter->get());
    }

    public function testFallbackCounterAddWithNegativeValue(): void
    {
        $counter = new FallbackCounter(10);

        $newValue = $counter->add(-3);

        $this->assertEquals(7, $newValue);
    }

    public function testFallbackCounterGet(): void
    {
        $counter = new FallbackCounter(42);

        $this->assertEquals(42, $counter->get());
    }

    public function testFallbackCounterSet(): void
    {
        $counter = new FallbackCounter();

        $counter->set(100);

        $this->assertEquals(100, $counter->get());
    }

    public function testFallbackCounterMultipleAddOperations(): void
    {
        $counter = new FallbackCounter();

        $counter->add(5);
        $counter->add(10);
        $counter->add(-3);

        $this->assertEquals(12, $counter->get());
    }

    public function testFallbackCounterAddReturnsNewValue(): void
    {
        $counter = new FallbackCounter(10);

        $result = $counter->add(5);

        $this->assertEquals(15, $result);
    }

    public function testFallbackCounterSetOverridesValue(): void
    {
        $counter = new FallbackCounter(10);

        $counter->set(20);
        $this->assertEquals(20, $counter->get());

        $counter->add(5);
        $this->assertEquals(25, $counter->get());

        $counter->set(0);
        $this->assertEquals(0, $counter->get());
    }

    public function testFallbackCounterAddZero(): void
    {
        $counter = new FallbackCounter(10);

        $newValue = $counter->add(0);

        $this->assertEquals(10, $newValue);
    }

    public function testFallbackCounterWithNegativeInitialValue(): void
    {
        $counter = new FallbackCounter(-5);

        $this->assertEquals(-5, $counter->get());

        $counter->add(10);
        $this->assertEquals(5, $counter->get());
    }

    public function testFallbackCounterSetNegativeValue(): void
    {
        $counter = new FallbackCounter();

        $counter->set(-100);

        $this->assertEquals(-100, $counter->get());
    }

    /**
     * @requires extension swoole
     */
    public function testSwooleCounterConstructWithInitialValue(): void
    {
        $counter = new SwooleCounter(10);

        $this->assertEquals(10, $counter->get());
    }

    /**
     * @requires extension swoole
     */
    public function testSwooleCounterConstructWithDefaultValue(): void
    {
        $counter = new SwooleCounter();

        $this->assertEquals(0, $counter->get());
    }

    /**
     * @requires extension swoole
     */
    public function testSwooleCounterAdd(): void
    {
        $counter = new SwooleCounter(5);

        $newValue = $counter->add(3);

        $this->assertEquals(8, $newValue);
        $this->assertEquals(8, $counter->get());
    }

    /**
     * @requires extension swoole
     */
    public function testSwooleCounterAddWithDefaultIncrement(): void
    {
        $counter = new SwooleCounter();

        $newValue = $counter->add();

        $this->assertEquals(1, $newValue);
    }

    /**
     * @requires extension swoole
     */
    public function testSwooleCounterAddWithNegativeValue(): void
    {
        $counter = new SwooleCounter(10);

        $newValue = $counter->add(-3);

        $this->assertEquals(7, $newValue);
    }

    /**
     * @requires extension swoole
     */
    public function testSwooleCounterGet(): void
    {
        $counter = new SwooleCounter(42);

        $this->assertEquals(42, $counter->get());
    }

    /**
     * @requires extension swoole
     */
    public function testSwooleCounterSet(): void
    {
        $counter = new SwooleCounter(10);

        $counter->set(100);

        $this->assertEquals(100, $counter->get());
    }

    /**
     * @requires extension swoole
     */
    public function testSwooleCounterMultipleAddOperations(): void
    {
        $counter = new SwooleCounter();

        $counter->add(5);
        $counter->add(10);
        $counter->add(-3);

        $this->assertEquals(12, $counter->get());
    }

    /**
     * @requires extension swoole
     */
    public function testSwooleCounterAtomicOperations(): void
    {
        $counter = new SwooleCounter(0);

        // Swoole\Atomic 保证原子性
        $values = [];
        for ($i = 0; $i < 10; ++$i) {
            $values[] = $counter->add();
        }

        // 所有值应该是唯一的递增序列
        $this->assertEquals(range(1, 10), $values);
        $this->assertEquals(10, $counter->get());
    }

    /**
     * @requires extension swoole
     */
    public function testSwooleCounterSetNegativeValue(): void
    {
        $counter = new SwooleCounter();

        // Swoole\Atomic 不支持负数，会转换为无符号整数
        $counter->set(-100);

        // -100 在无符号 32 位整数中表示为 4294967196
        $this->assertEquals(4294967196, $counter->get());
    }

    /**
     * @requires extension swoole
     */
    public function testSwooleCounterWithLargeValues(): void
    {
        $counter = new SwooleCounter();

        $largeValue = 1000000;
        $counter->set($largeValue);

        $this->assertEquals($largeValue, $counter->get());

        $counter->add($largeValue);
        $this->assertEquals(2 * $largeValue, $counter->get());
    }

    public function testCounterInterfaceContract(): void
    {
        $counter = new FallbackCounter();

        // 验证实现了 CounterInterface
        $this->assertInstanceOf(CounterInterface::class, $counter);
    }

    /**
     * @requires extension swoole
     */
    public function testSwooleCounterInterfaceContract(): void
    {
        $counter = new SwooleCounter();

        // 验证实现了 CounterInterface
        $this->assertInstanceOf(CounterInterface::class, $counter);
    }
}
