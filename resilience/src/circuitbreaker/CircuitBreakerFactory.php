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
 * 熔断器工厂接口.
 */
interface CircuitBreakerFactory
{
    /**
     * 按名称获取熔断器，同名熔断器会被复用.
     */
    public function create(string $name): CircuitBreaker;
}
