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
use kuiper\resilience\core\Counter;

/**
 * 半开状态，放行少量探测请求.
 */
class HalfOpenState implements CircuitBreakerState
{
    /**
     * HalfOpenState constructor.
     *
     * @param CircuitBreakerImpl    $circuitBreaker         所属熔断器
     * @param int                   $attempts               已经尝试的次数
     * @param CircuitBreakerMetrics $metrics                半开状态的度量指标
     * @param Counter               $permittedNumberOfCalls 剩余允许通过的调用次数
     */
    public function __construct(
        private readonly CircuitBreakerImpl $circuitBreaker,
        private readonly int $attempts,
        private readonly CircuitBreakerMetrics $metrics,
        private readonly Counter $permittedNumberOfCalls,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function tryAcquirePermission(): bool
    {
        // 配额消费必须是原子操作：get+decrement 两步在 Redis 等共享后端上
        // 会被并发协程/worker 交错，把配额扣成负数，半开状态从此放不出探测请求
        if ($this->permittedNumberOfCalls->tryConsume()) {
            return true;
        }
        // 配额耗尽时保持半开：转 CLOSED / OPEN 由探测结果判定驱动，
        // 避免探测请求尚在执行时被新的请求提前打回 OPEN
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
        $this->permittedNumberOfCalls->increment();
    }

    /**
     * {@inheritDoc}
     */
    public function onError(int $duration, \Throwable $exception): void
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
        return $this->attempts;
    }

    /**
     * {@inheritDoc}
     */
    public function getState(): State
    {
        return State::HALF_OPEN;
    }

    private function checkIfThresholdsExceeded(Result $result): void
    {
        if (Result::hasExceededThresholds($result)) {
            $this->circuitBreaker->transitionToOpenState();
        }
        if (Result::BELOW_THRESHOLDS === $result) {
            $this->circuitBreaker->transitionToCloseState();
        }
    }
}
