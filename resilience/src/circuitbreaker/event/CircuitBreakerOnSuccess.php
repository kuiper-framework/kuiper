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
 * 熔断器记录一次成功调用.
 */
class CircuitBreakerOnSuccess
{
    /**
     * CircuitBreakerOnSuccess constructor.
     *
     * @param CircuitBreaker $circuitBreaker 所属熔断器
     * @param int            $duration       调用耗时（毫秒）
     */
    public function __construct(
        private readonly CircuitBreaker $circuitBreaker,
        private readonly int $duration,
    ) {
    }

    public function getCircuitBreaker(): CircuitBreaker
    {
        return $this->circuitBreaker;
    }

    public function getDuration(): int
    {
        return $this->duration;
    }
}
