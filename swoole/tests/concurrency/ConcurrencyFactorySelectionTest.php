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

use kuiper\swoole\SwooleHelper;
use PHPUnit\Framework\TestCase;

/**
 * ConcurrencyFactory 的实现选择必须与 SwooleHelper::isEnabled() 一致：
 * Swoole 可用时返回 Swoole 实现，不可用时返回 Fallback 实现。
 *
 * 已有 ConcurrencyFactoryTest 覆盖了两种环境下的具体类型；
 * 这里补充「工厂选择与环境探测结果始终一致」这一不变式。
 */
class ConcurrencyFactorySelectionTest extends TestCase
{
    public function testCounterImplementationMatchesSwooleAvailability(): void
    {
        $counter = ConcurrencyFactory::createCounter();

        if (SwooleHelper::isEnabled()) {
            $this->assertInstanceOf(SwooleCounter::class, $counter);
        } else {
            $this->assertInstanceOf(FallbackCounter::class, $counter);
        }
    }

    public function testLockImplementationMatchesSwooleAvailability(): void
    {
        $lock = ConcurrencyFactory::createLock();

        if (SwooleHelper::isEnabled()) {
            // 协程感知混合锁（死锁修复，原 SwooleLock）：协程内走 Channel
            // 信号量，非协程内部转发 SwooleLock
            $this->assertInstanceOf(CoroutineAwareLock::class, $lock);
        } else {
            $this->assertInstanceOf(FallbackLock::class, $lock);
        }
    }

    public function testFactoryAlwaysReturnsTheSameImplementationType(): void
    {
        $first = ConcurrencyFactory::createCounter();
        $second = ConcurrencyFactory::createCounter();

        $this->assertSame($first::class, $second::class);
    }

    public function testCounterKeepsTheGivenInitialValue(): void
    {
        $counter = ConcurrencyFactory::createCounter(7);

        $this->assertSame(7, $counter->get());
    }

    public function testCreatedLockCanBeAcquiredAndReleased(): void
    {
        $lock = ConcurrencyFactory::createLock();

        $this->assertTrue($lock->lock());
        $this->assertTrue($lock->unlock());
    }
}
