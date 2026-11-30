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

use kuiper\resilience\circuitbreaker\exception\CallNotPermittedException;

/**
 * 强制打开状态，始终拒绝请求.
 */
class ForcedOpenState implements CircuitBreakerState
{
    private readonly CircuitBreakerMetrics $metrics;

    /**
     * ForcedOpenState constructor.
     *
     * @param CircuitBreakerImpl $circuitBreaker 所属熔断器
     * @param int                $attempts       已经尝试的次数
     */
    public function __construct(
        private readonly CircuitBreakerImpl $circuitBreaker,
        private readonly int $attempts,
    ) {
        $this->metrics = $circuitBreaker->getMetrics();
    }

    /**
     * {@inheritDoc}
     */
    public function tryAcquirePermission(): bool
    {
        $this->metrics->onCallNotPermitted();

        return false;
    }

    /**
     * {@inheritDoc}
     */
    public function acquirePermission(): void
    {
        if (!$this->tryAcquirePermission()) {
            throw new CallNotPermittedException();
        }
    }

    /**
     * {@inheritDoc}
     */
    public function releasePermission(): void
    {
        // 强制打开状态无需限流
    }

    /**
     * {@inheritDoc}
     */
    public function onError(int $duration, \Exception $exception): void
    {
        // 强制打开状态不统计调用结果
    }

    /**
     * {@inheritDoc}
     */
    public function onSuccess(int $duration): void
    {
        // 强制打开状态不统计调用结果
    }

    /**
     * {@inheritDoc}
     */
    public function attempts(): int
    {
        return $this->attempts;
    }

    /**
     * {@inheritDoc}
     */
    public function getState(): State
    {
        return State::FORCED_OPEN;
    }
}
