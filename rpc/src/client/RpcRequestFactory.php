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

use kuiper\rpc\attribute\RpcClient;
use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\transporter\Endpoint;
use kuiper\serializer\SerializerInterface;

/**
 * Default implementation of RpcRequestFactoryInterface.
 * Extracts RpcClient attribute from the proxy and builds the RpcRequest.
 */
class RpcRequestFactory implements RpcRequestFactoryInterface
{
    public function __construct(
        private readonly SerializerInterface $serializer,
        /**
         * 客户端配置的服务地址，附加到每个请求上；HTTP codec 据此生成请求 URL.
         */
        private readonly ?Endpoint $endpoint = null,
    ) {
    }

    /**
     * @param array<mixed> $args
     */
    public function createRequest(object $proxy, string $method, array $args): \kuiper\rpc\message\RpcRequestInterface
    {
        $rpcClient = $this->getRpcClientAttribute($proxy);
        $serviceLocator = new ServiceLocatorImpl(
            $rpcClient->getService(),
            $rpcClient->getNs(),
            $rpcClient->getVersion()
        );

        // 序列化 DTO 参数
        $serializedArgs = [];
        foreach ($args as $name => $value) {
            $serializedArgs[$name] = $this->serializeArgument($value);
        }

        $rpcMethod = new RpcMethod($proxy, $serviceLocator, $method, $serializedArgs);
        $request = new RpcRequest($rpcMethod, [], $this->endpoint);

        $serialization = $rpcClient->getSerialization();
        if (!empty($serialization) && 'jsonrpc' !== $serialization) {
            $request = $request->withAttribute('serialization', $serialization);
        }

        return $request;
    }

    protected function getRpcClientAttribute(object $proxy): RpcClient
    {
        $reflectionClass = new \ReflectionClass($proxy);
        $attributes = $reflectionClass->getAttributes(RpcClient::class, \ReflectionAttribute::IS_INSTANCEOF);
        if (empty($attributes)) {
            // 代理类不带注解，注解在它实现的业务接口上
            foreach ($reflectionClass->getInterfaces() as $interface) {
                $attributes = $interface->getAttributes(RpcClient::class, \ReflectionAttribute::IS_INSTANCEOF);
                if (!empty($attributes)) {
                    break;
                }
            }
        }
        if (empty($attributes)) {
            return new RpcClient();
        }

        return $attributes[0]->newInstance();
    }

    private function serializeArgument(mixed $value): mixed
    {
        // 标量和 null 直接返回
        if (null === $value || is_scalar($value)) {
            return $value;
        }

        // 数组也必须走 normalize：Serializer::normalize 本身递归处理数组，
        // 原实现对数组原样返回，数组内嵌的 DTO json_encode 后变成
        // 带 \0ClassName\0 前缀私有属性的脏 JSON（私有属性全部丢失）
        return $this->serializer->normalize($value);
    }
}
