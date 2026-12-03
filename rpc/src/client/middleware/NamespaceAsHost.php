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

use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\message\RpcResponseInterface;
use kuiper\rpc\middleware\MiddlewareInterface;
use kuiper\rpc\RpcRequestHandlerInterface;

/**
 * 零配置寻址的运行时兜底：endpoint 的 host 为空时，用请求的服务命名空间（ns）补齐.
 *
 * 与 v0.8 的同名中间件语义一致：ns 既是协议命名空间，也是 k8s headless Service
 * 的名字，用它作主机名即可由集群 DNS 解析到服务 pod IP，无需配置服务地址。
 *
 * 框架自建的客户端（{@see \kuiper\rpc\RpcClientConfiguration}）在装配 endpoint
 * 时就已把 ns 写进 host，因此中间件链里它通常什么都不做；挂上它是为了保证
 * 手工装配 RpcExecutorFactory、或自定义中间件替换 endpoint 的场景仍然可用。
 * 该中间件默认挂在客户端链上（服务发现之后、用户配置的中间件之前）。
 */
class NamespaceAsHost implements MiddlewareInterface
{
    public function __construct(
        private readonly ?int $port = null,
        private readonly ?string $subDomain = null,
    ) {
    }

    public function process(RpcRequestInterface $request, RpcRequestHandlerInterface $handler): RpcResponseInterface
    {
        $endpoint = $request->getEndpoint();
        if (null === $endpoint || '' !== $endpoint->getHost()) {
            return $handler->handle($request);
        }

        $namespace = $request->getRpcMethod()->getServiceLocator()->getNamespace();
        if ('' === $namespace) {
            return $handler->handle($request);
        }

        $endpoint = $endpoint->withHost($namespace.($this->subDomain ?? ''));
        if (null !== $this->port) {
            $endpoint = $endpoint->withPort($this->port);
        }

        return $handler->handle($request->withEndpoint($endpoint));
    }
}
