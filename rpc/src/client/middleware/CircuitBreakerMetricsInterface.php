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

namespace kuiper\rpc\client\middleware;

/**
 * Observer interface for CircuitBreaker state transitions and call outcomes.
 * Implementations can export metrics to Prometheus, StatsD, or any monitoring system.
 */
interface CircuitBreakerMetricsInterface
{
    /**
     * Called when a call succeeds.
     */
    public function onSuccess(string $serviceName): void;

    /**
     * Called when a call fails.
     */
    public function onFailure(string $serviceName): void;

    /**
     * Called when a call is rejected because the circuit is open.
     */
    public function onCallNotPermitted(string $serviceName): void;

    /**
     * Called when the circuit state transitions.
     *
     * @param int $fromState one of CircuitBreaker::STATE_*
     * @param int $toState   one of CircuitBreaker::STATE_*
     */
    public function onStateTransition(string $serviceName, int $fromState, int $toState): void;
}
