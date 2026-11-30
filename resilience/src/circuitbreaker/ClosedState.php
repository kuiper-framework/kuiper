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

use kuiper\resilience\circuitbreaker\event\CircuitBreakerOnFailureRateExceeded;
use kuiper\resilience\circuitbreaker\event\CircuitBreakerOnSlowCallRateExceeded;

/**
 * 关闭状态，正常放行请求并统计调用结果.
 */
class ClosedState implements CircuitBreakerState
{
    private readonly CircuitBreakerMetrics $metrics;

    /**
     * ClosedState constructor.
     *
     * @param CircuitBreakerImpl $circuitBreaker 所属熔断器
     */
    public function __construct(
        private readonly CircuitBreakerImpl $circuitBreaker,
    ) {
        $this->metrics = $circuitBreaker->getMetrics();
    }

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
        // 关闭状态无需限流
    }

    /**
     * {@inheritDoc}
     */
    public function releasePermission(): void
    {
        // 关闭状态无需限流
    }

    /**
     * {@inheritDoc}
     */
    public function onError(int $duration, \Exception $exception): void
    {
        $this->checkIfThresholdsExceeded($this->metrics->onError($duration));
    }

    /**
     * {@inheritDoc}
     */
    public function onSuccess(int $duration): void
    {
        $this->checkIfThresholdsExceeded($this->metrics->onSuccess($duration));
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
        return State::CLOSED;
    }

    private function checkIfThresholdsExceeded(Result $result): void
    {
        if (Result::hasExceededThresholds($result)) {
            if (Result::hasFailureRateExceededThreshold($result)) {
                $this->circuitBreaker->getEventDispatcher()->dispatch(
                    new CircuitBreakerOnFailureRateExceeded($this->circuitBreaker, $this->metrics->getFailureRate())
                );
            }
            if (Result::hasSlowCallRateExceededThreshold($result)) {
                $this->circuitBreaker->getEventDispatcher()->dispatch(
                    new CircuitBreakerOnSlowCallRateExceeded($this->circuitBreaker, $this->metrics->getSlowCallRate())
                );
            }
            $this->circuitBreaker->transitionToOpenState();
        }
    }
}
