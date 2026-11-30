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

namespace kuiper\rpc\server;

use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\message\RpcResponse;
use kuiper\rpc\message\RpcResponseInterface;

/**
 * 默认的服务端响应工厂.
 *
 * RPC 客户端约定 result 必须是一个数组，并通过 result[0] 取出实际返回值，
 * 因此这里统一把方法返回值包装成单元素数组。
 */
final class DefaultRpcServerResponseFactory implements RpcServerResponseFactoryInterface
{
    public function createResponse(RpcRequestInterface $request, mixed $result): RpcResponseInterface
    {
        return new RpcResponse($request, [$result]);
    }

    public function createResultResponse(RpcRequestInterface $request, array $results): RpcResponseInterface
    {
        // 结果本身就是 [返回值, ...out 参数]，不能再包一层
        return new RpcResponse($request, $results);
    }

    public function createErrorResponse(RpcRequestInterface $request, \Throwable $error): RpcResponseInterface
    {
        return new RpcResponse($request, [], $error);
    }
}
