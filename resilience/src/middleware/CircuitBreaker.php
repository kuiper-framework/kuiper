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

namespace kuiper\resilience\middleware;

use kuiper\resilience\circuitbreaker\CircuitBreakerFactory;
use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\message\RpcResponseInterface;
use kuiper\rpc\middleware\MiddlewareInterface;
use kuiper\rpc\RpcRequestHandlerInterface;

/**
 * 基于 resilience 熔断器的客户端中间件.
 *
 * 与 {@see \kuiper\rpc\client\middleware\CircuitBreaker}（轻量版）相比，
 * 这里使用完整的熔断判定：失败率 + 滑动窗口 + 最少调用数门槛 + 慢调用率，
 * 并支持分布式状态共享（StateStore）。
 *
 * 使用方式：在客户端配置里写类名即可（配置类的 `middlewares` 键）：
 *
 * ```php
 * 'middlewares' => [
 *     \kuiper\resilience\middleware\CircuitBreaker::class,
 * ]
 * ```
 *
 * 熔断拒绝时抛出 {@see \kuiper\resilience\circuitbreaker\exception\CallNotPermittedException}，
 * 调用方可据此降级。
 */
class CircuitBreaker implements MiddlewareInterface
{
    public function __construct(
        private readonly CircuitBreakerFactory $circuitBreakerFactory,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function process(RpcRequestInterface $request, RpcRequestHandlerInterface $handler): RpcResponseInterface
    {
        $name = $request->getRpcMethod()->getServiceLocator()->getName();
        $result = $this->circuitBreakerFactory->create($name)->call([$handler, 'handle'], $request);

        if (!$result instanceof RpcResponseInterface) {
            throw new \RuntimeException('Circuit breaker middleware expected an RPC response');
        }

        return $result;
    }
}
