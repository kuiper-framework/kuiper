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

namespace kuiper\rpc\server\middleware;

use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\message\RpcResponseInterface;
use kuiper\rpc\middleware\MiddlewareInterface;
use kuiper\rpc\RpcRequestHandlerInterface;
use kuiper\rpc\server\RpcServerResponseFactoryInterface;

/**
 * 异常转换中间件.
 *
 * 把下游抛出的异常转换为 JSON-RPC 错误响应。
 *
 * 实现说明：旧版本（swoole 分支）依赖 kuiper\rpc\ErrorHandlerInterface，
 * v0.9 没有该接口，但已经有等价能力——RpcServerResponseFactoryInterface::createErrorResponse()
 * （默认实现 DefaultRpcServerResponseFactory）。因此这里直接复用它，
 * 不再为框架新增一个只有单一实现的接口。
 */
class Error implements MiddlewareInterface
{
    public function __construct(
        private readonly RpcServerResponseFactoryInterface $responseFactory,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function process(RpcRequestInterface $request, RpcRequestHandlerInterface $handler): RpcResponseInterface
    {
        try {
            return $handler->handle($request);
        } catch (\Throwable $e) {
            return $this->responseFactory->createErrorResponse($request, $e);
        }
    }
}
