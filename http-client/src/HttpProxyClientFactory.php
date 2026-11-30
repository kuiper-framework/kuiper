<?php

declare(strict_types=1);

namespace kuiper\http\client;

use GuzzleHttp\ClientInterface;
use kuiper\reflection\ReflectionDocBlockFactoryInterface;
use kuiper\rpc\client\ProxyGenerator;
use kuiper\rpc\client\RpcResponseFactoryInterface;
use kuiper\serializer\NormalizerInterface;

/**
 * 为标注 #[HttpClient] 的接口创建代理对象.
 *
 * 代理方法调用会由 {@see HttpRpcExecutorFactory} 转换为 HTTP 请求。
 */
class HttpProxyClientFactory
{
    private ?RpcResponseFactoryInterface $rpcResponseFactory = null;

    public function __construct(
        private readonly ClientInterface $httpClient,
        private readonly NormalizerInterface $normalizer,
        private readonly ?ReflectionDocBlockFactoryInterface $docBlockFactory = null,
    ) {
    }

    public function setRpcResponseFactory(?RpcResponseFactoryInterface $rpcResponseFactory): void
    {
        $this->rpcResponseFactory = $rpcResponseFactory;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $interfaceClass
     *
     * @return T
     */
    public function create(string $interfaceClass): object
    {
        $generatedClass = (new ProxyGenerator())->generate($interfaceClass);
        $generatedClass->eval();
        $class = $generatedClass->getClassName();

        /** @var T $proxy */
        $proxy = new $class(new HttpRpcExecutorFactory(
            $this->httpClient,
            $interfaceClass,
            $this->normalizer,
            $this->docBlockFactory,
            $this->rpcResponseFactory
        ));

        return $proxy;
    }
}
