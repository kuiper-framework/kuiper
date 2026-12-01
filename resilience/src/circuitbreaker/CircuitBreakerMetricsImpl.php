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

use kuiper\resilience\core\Counter;
use kuiper\resilience\core\Metrics;
use kuiper\resilience\core\Outcome;
use kuiper\resilience\core\Snapshot;

/**
 * 熔断器度量指标实现.
 */
class CircuitBreakerMetricsImpl implements CircuitBreakerMetrics
{
    private Snapshot $snapshot;

    private readonly int $minimumNumberOfCalls;

    /**
     * CircuitBreakerMetricsImpl constructor.
     */
    public function __construct(
        private readonly Counter $numberOfNotPermittedCalls,
        private readonly Metrics $metrics,
        private readonly CircuitBreakerConfig $config,
    ) {
        if (SlideWindowType::COUNT_BASED === $metrics->getWindowType()) {
            $this->minimumNumberOfCalls = min($config->getMinimumNumberOfCalls(), $metrics->getWindowSize());
        } else {
            $this->minimumNumberOfCalls = $config->getMinimumNumberOfCalls();
        }
        $this->snapshot = Snapshot::dummy();
    }

    /**
     * {@inheritDoc}
     */
    public function onCallNotPermitted(): void
    {
        $this->numberOfNotPermittedCalls->increment();
    }

    /**
     * 记录一次成功调用并检查阈值是否被超过.
     *
     * @return Result 阈值检查结果
     */
    public function onSuccess(int $duration): Result
    {
        if ($duration > $this->config->getSlowCallDurationThreshold()) {
            $this->snapshot = $this->metrics->record($duration, Outcome::SLOW_SUCCESS);
        } else {
            $this->snapshot = $this->metrics->record($duration, Outcome::SUCCESS);
        }

        return $this->checkIfThresholdsExceeded();
    }

    /**
     * 记录一次失败调用并检查阈值是否被超过.
     *
     * @return Result 阈值检查结果
     */
    public function onError(int $duration): Result
    {
        if ($duration > $this->config->getSlowCallDurationThreshold()) {
            $this->snapshot = $this->metrics->record($duration, Outcome::SLOW_ERROR);
        } else {
            $this->snapshot = $this->metrics->record($duration, Outcome::ERROR);
        }

        return $this->checkIfThresholdsExceeded();
    }

    private function checkIfThresholdsExceeded(): Result
    {
        $failureRateInPercentage = $this->getFailureRate();
        $slowCallsInPercentage = $this->getSlowCallRate();

        if (CircuitBreakerMetrics::RATE_NOT_AVAILABLE === $failureRateInPercentage || CircuitBreakerMetrics::RATE_NOT_AVAILABLE === $slowCallsInPercentage) {
            return Result::BELOW_MINIMUM_CALLS_THRESHOLD;
        }
        if ($failureRateInPercentage >= $this->config->getFailureRateThreshold()
            && $slowCallsInPercentage >= $this->config->getSlowCallRateThreshold()) {
            return Result::ABOVE_THRESHOLDS;
        }
        if ($failureRateInPercentage >= $this->config->getFailureRateThreshold()) {
            return Result::FAILURE_RATE_ABOVE_THRESHOLDS;
        }

        if ($slowCallsInPercentage >= $this->config->getSlowCallRateThreshold()) {
            return Result::SLOW_CALL_RATE_ABOVE_THRESHOLDS;
        }

        return Result::BELOW_THRESHOLDS;
    }

    /**
     * {@inheritDoc}
     */
    public function getFailureRate(): float
    {
        $calls = $this->snapshot->getNumberOfCalls();
        if (0 === $calls || $calls < $this->minimumNumberOfCalls) {
            return CircuitBreakerMetrics::RATE_NOT_AVAILABLE;
        }

        return $this->snapshot->getNumberOfFailedCalls() * 100 / $calls;
    }

    /**
     * {@inheritDoc}
     */
    public function getSlowCallRate(): float
    {
        $calls = $this->snapshot->getNumberOfCalls();
        if (0 === $calls || $calls < $this->minimumNumberOfCalls) {
            return CircuitBreakerMetrics::RATE_NOT_AVAILABLE;
        }

        return $this->snapshot->getNumberOfSlowCalls() * 100 / $calls;
    }

    /**
     * {@inheritDoc}
     */
    public function getNumberOfSlowCalls(): int
    {
        return $this->snapshot->getNumberOfSlowCalls();
    }

    /**
     * {@inheritDoc}
     */
    public function getNumberOfSlowSuccessfulCalls(): int
    {
        return $this->snapshot->getNumberOfSlowSuccessfulCalls();
    }

    /**
     * {@inheritDoc}
     */
    public function getNumberOfSlowFailedCalls(): int
    {
        return $this->snapshot->getNumberOfSlowFailedCalls();
    }

    /**
     * {@inheritDoc}
     */
    public function getNumberOfBufferedCalls(): int
    {
        return $this->snapshot->getNumberOfCalls();
    }

    /**
     * {@inheritDoc}
     */
    public function getNumberOfFailedCalls(): int
    {
        return $this->snapshot->getNumberOfFailedCalls();
    }

    /**
     * {@inheritDoc}
     */
    public function getNumberOfSuccessfulCalls(): int
    {
        return $this->snapshot->getNumberOfSuccessfulCalls();
    }

    /**
     * {@inheritDoc}
     */
    public function getNumberOfNotPermittedCalls(): int
    {
        return $this->numberOfNotPermittedCalls->get();
    }

    /**
     * {@inheritDoc}
     */
    public function reset(): void
    {
        $this->metrics->reset();
    }
}
