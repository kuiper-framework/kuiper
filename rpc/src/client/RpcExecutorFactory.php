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

namespace kuiper\rpc\client;

use kuiper\reflection\ReflectionDocBlockFactoryInterface;
use kuiper\rpc\middleware\MiddlewareInterface;
use kuiper\serializer\Serializer;
use kuiper\serializer\SerializerInterface;

class RpcExecutorFactory implements RpcExecutorFactoryInterface
{
    /**
     * @param MiddlewareInterface[] $middlewares
     */
    public function __construct(
        private readonly RequestHandlerInterface $handler,
        private readonly array $middlewares = [],
        private readonly ?RpcRequestFactoryInterface $rpcRequestFactory = null,
        private readonly ?SerializerInterface $serializer = null,
        private readonly ?ReflectionDocBlockFactoryInterface $reflectionDocBlockFactory = null,
    ) {
    }

    /**
     * @param array<mixed> $args
     */
    public function createExecutor(object $proxy, string $method, array $args): RpcExecutorInterface
    {
        $serializer = $this->serializer ?? new Serializer();

        $factory = $this->rpcRequestFactory
            ?? new RpcRequestFactory($serializer);

        return new RpcExecutor(
            $this->handler,
            $factory->createRequest($proxy, $method, $args),
            $this->middlewares,
            $serializer,
            $this->reflectionDocBlockFactory,
        );
    }
}
