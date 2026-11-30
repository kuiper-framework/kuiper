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
 * 打开状态，拒绝所有请求，直到等待时长结束.
 */
class OpenState implements CircuitBreakerState
{
    private readonly CircuitBreakerMetrics $metrics;

    private readonly int $retryAfterWaitDuration;

    /**
     * OpenState constructor.
     *
     * @param CircuitBreakerImpl $circuitBreaker  所属熔断器
     * @param int                $attempts        已经尝试的次数
     * @param int                $stateChangeTime 进入 OPEN 状态的时间戳（毫秒）
     */
    public function __construct(
        private readonly CircuitBreakerImpl $circuitBreaker,
        private readonly int $attempts,
        int $stateChangeTime,
    ) {
        $this->metrics = $circuitBreaker->getMetrics();
        $this->retryAfterWaitDuration = $stateChangeTime + $circuitBreaker->getConfig()->getWaitIntervalInOpenState($this->attempts);
    }

    /**
     * {@inheritDoc}
     */
    public function tryAcquirePermission(): bool
    {
        if ($this->circuitBreaker->getCurrentTimestamp() > $this->retryAfterWaitDuration) {
            $this->circuitBreaker->transitionToHalfOpen();

            return $this->circuitBreaker->tryAcquirePermission();
        }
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
        // 打开状态无需限流
    }

    /**
     * {@inheritDoc}
     */
    public function onError(int $duration, \Exception $exception): void
    {
        $this->metrics->onError($duration);
    }

    /**
     * {@inheritDoc}
     */
    public function onSuccess(int $duration): void
    {
        $this->metrics->onSuccess($duration);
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
        return State::OPEN;
    }
}
