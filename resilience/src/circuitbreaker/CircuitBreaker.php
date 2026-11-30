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
 * 熔断器接口.
 */
interface CircuitBreaker
{
    /**
     * 装饰一个待保护的调用.
     *
     * @param callable $call 待保护的调用
     *
     * @return callable 装饰之后的调用
     */
    public function decorate(callable $call): callable;

    /**
     * 通过熔断器执行一次调用.
     *
     * @param callable $call    待保护的调用
     * @param mixed    ...$args 调用参数
     *
     * @return mixed 调用结果
     */
    public function call(callable $call, mixed ...$args): mixed;

    /**
     * 熔断器的名称.
     */
    public function getName(): string;

    /**
     * 获取熔断器的度量指标.
     */
    public function getMetrics(): CircuitBreakerMetrics;
}
