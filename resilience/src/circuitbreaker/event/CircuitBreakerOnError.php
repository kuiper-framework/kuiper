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
 * 熔断器记录一次失败调用.
 */
class CircuitBreakerOnError
{
    /**
     * CircuitBreakerOnError constructor.
     *
     * @param CircuitBreaker $circuitBreaker 所属熔断器
     * @param int            $duration       调用耗时（毫秒）
     * @param \Throwable     $exception      抛出的异常（含 \Error）
     */
    public function __construct(
        private readonly CircuitBreaker $circuitBreaker,
        private readonly int $duration,
        private readonly \Throwable $exception,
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

    public function getException(): \Throwable
    {
        return $this->exception;
    }
}
