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

namespace kuiper\resilience\circuitbreaker\event;

use kuiper\resilience\circuitbreaker\CircuitBreaker;

/**
 * 熔断器慢调用率超过阈值.
 */
class CircuitBreakerOnSlowCallRateExceeded
{
    /**
     * CircuitBreakerOnSlowCallRateExceeded constructor.
     *
     * @param CircuitBreaker $circuitBreaker 所属熔断器
     * @param float          $slowCallRate   当前慢调用率（百分比）
     */
    public function __construct(
        private readonly CircuitBreaker $circuitBreaker,
        private readonly float $slowCallRate,
    ) {
    }

    public function getCircuitBreaker(): CircuitBreaker
    {
        return $this->circuitBreaker;
    }

    public function getSlowCallRate(): float
    {
        return $this->slowCallRate;
    }
}
