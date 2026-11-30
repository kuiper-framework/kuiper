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

namespace kuiper\resilience\circuitbreaker;

/**
 * 禁用状态，熔断器完全不生效.
 */
class DisabledState implements CircuitBreakerState
{
    /**
     * {@inheritDoc}
     */
    public function tryAcquirePermission(): bool
    {
        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function acquirePermission(): void
    {
        // 禁用状态无需限流
    }

    /**
     * {@inheritDoc}
     */
    public function releasePermission(): void
    {
        // 禁用状态无需限流
    }

    /**
     * {@inheritDoc}
     */
    public function onError(int $duration, \Exception $exception): void
    {
        // 禁用状态不统计调用结果
    }

    /**
     * {@inheritDoc}
     */
    public function onSuccess(int $duration): void
    {
        // 禁用状态不统计调用结果
    }

    /**
     * {@inheritDoc}
     */
    public function attempts(): int
    {
        return 0;
    }

    /**
     * {@inheritDoc}
     */
    public function getState(): State
    {
        return State::DISABLED;
    }
}
