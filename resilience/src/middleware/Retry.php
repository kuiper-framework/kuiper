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

use kuiper\resilience\retry\RetryFactory;
use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\message\RpcResponseInterface;
use kuiper\rpc\middleware\MiddlewareInterface;
use kuiper\rpc\RpcRequestHandlerInterface;

/**
 * 基于 resilience 重试器的客户端中间件.
 *
 * 与 {@see \kuiper\rpc\client\middleware\Retry}（轻量版）相比，
 * 这里支持可配置的可重试/忽略异常、指数退避（带抖动）、重试指标与事件，
 * 并且等待通过可注入的 {@see \kuiper\resilience\core\Clock} 完成
 * （Swoole 协程环境下不会阻塞其它协程）。
 *
 * 使用方式：在客户端配置里写类名即可（配置类的 `middlewares` 键）：
 *
 * ```php
 * 'middlewares' => [
 *     \kuiper\resilience\middleware\Retry::class,
 * ]
 * ```
 *
 * 重试实例按「服务名::方法名」区分，可为不同方法配置不同的重试策略。
 */
class Retry implements MiddlewareInterface
{
    public function __construct(
        private readonly RetryFactory $retryFactory,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function process(RpcRequestInterface $request, RpcRequestHandlerInterface $handler): RpcResponseInterface
    {
        $rpcMethod = $request->getRpcMethod();
        $name = $rpcMethod->getServiceLocator()->getName().'::'.$rpcMethod->getMethodName();
        $result = $this->retryFactory->create($name)->call([$handler, 'handle'], $request);

        if (!$result instanceof RpcResponseInterface) {
            throw new \RuntimeException('Retry middleware expected an RPC response');
        }

        return $result;
    }
}
