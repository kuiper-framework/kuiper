<?php

declare(strict_types=1);

namespace kuiper\rpc\client\tests;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Response;
use kuiper\rpc\client\DefaultRpcRequestHandler;
use kuiper\rpc\client\ProxyGenerator;
use kuiper\rpc\client\RpcExecutorFactory;
use kuiper\rpc\client\RpcRequestFactory;
use kuiper\rpc\codec\CodecRegistry;
use kuiper\rpc\codec\HttpJsonRpcCodec;
use kuiper\rpc\transporter\Endpoint;
use kuiper\rpc\transporter\GuzzleHttpTransporter;
use kuiper\serializer\normalizer\DateTimeNormalizer;
use kuiper\serializer\Serializer;
use PHPUnit\Framework\TestCase;

class RpcClientIntegrationTest extends TestCase
{
    public function testGetOrderEndToEnd(): void
    {
        // 1. Mock Guzzle ClientInterface，返回 JSON-RPC 响应
        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->method('send')->willReturn(
            new Response(200, [], json_encode([
                'jsonrpc' => '2.0',
                // Result must be wrapped in array for $result[0] unwrapping
                'result' => [[
                    'order_id' => 'ORD-001',
                    'status' => 'completed',
                    'amount' => 99.99,
                    'created_at' => '2024-01-15T10:00:00+00:00',
                ]],
                'id' => 1,
            ]))
        );

        // 2. 构造完整调用链（必须注册 HttpJsonRpcCodec）
        $transporter = new GuzzleHttpTransporter($httpClient);
        $handler = new DefaultRpcRequestHandler($transporter, new CodecRegistry([new HttpJsonRpcCodec()]));
        $serializer = new Serializer(null, [\DateTimeImmutable::class => new DateTimeNormalizer()]);
        $executorFactory = new RpcExecutorFactory($handler, [], new RpcRequestFactory($serializer, Endpoint::fromString('http://127.0.0.1:8080/rpc')), $serializer, null);
        $proxyGenerator = new ProxyGenerator();
        $generated = $proxyGenerator->generate(fixtures\OrderServiceInterface::class);

        // 3. eval 代理类代码并实例化
        $generated->eval();
        $proxyClass = $generated->getClassName();
        $proxy = new $proxyClass($executorFactory);
        $result = $proxy->getOrder('ORD-001');

        // 4. Assert - Order is auto-deserialized by framework
        $this->assertInstanceOf(fixtures\Order::class, $result);
        $this->assertEquals('ORD-001', $result->orderId);
        $this->assertEquals('completed', $result->status);
        $this->assertEquals(99.99, $result->amount);
    }

    public function testCreateOrderEndToEnd(): void
    {
        $createOrder = new fixtures\CreateOrder('PROD-001', 2, 49.99);

        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->method('send')->willReturn(
            new Response(200, [], json_encode([
                'jsonrpc' => '2.0',
                'result' => [12345],  // result 必须为数组
                'id' => 1,
            ]))
        );

        $transporter = new GuzzleHttpTransporter($httpClient);
        $handler = new DefaultRpcRequestHandler($transporter, new CodecRegistry([new HttpJsonRpcCodec()]));
        $serializer = new Serializer(null, [\DateTimeImmutable::class => new DateTimeNormalizer()]);
        $executorFactory = new RpcExecutorFactory($handler, [], new RpcRequestFactory($serializer, Endpoint::fromString('http://127.0.0.1:8080/rpc')), $serializer, null);
        $proxyGenerator = new ProxyGenerator();
        $generated = $proxyGenerator->generate(fixtures\OrderServiceInterface::class);

        $generated->eval();
        $proxyClass = $generated->getClassName();
        $proxy = new $proxyClass($executorFactory);
        $result = $proxy->createOrder($createOrder);

        $this->assertEquals(12345, $result);
    }

    public function testRpcErrorThrowsException(): void
    {
        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->method('send')->willReturn(
            new Response(200, [], json_encode([
                'jsonrpc' => '2.0',
                'error' => [
                    'code' => -32600,
                    'message' => 'Invalid Request',
                ],
                'id' => 1,
            ]))
        );

        $transporter = new GuzzleHttpTransporter($httpClient);
        $handler = new DefaultRpcRequestHandler($transporter, new CodecRegistry([new HttpJsonRpcCodec()]));
        $serializer = new Serializer(null, [\DateTimeImmutable::class => new DateTimeNormalizer()]);
        $executorFactory = new RpcExecutorFactory($handler, [], new RpcRequestFactory($serializer, Endpoint::fromString('http://127.0.0.1:8080/rpc')), $serializer, null);
        $proxyGenerator = new ProxyGenerator();
        $generated = $proxyGenerator->generate(fixtures\OrderServiceInterface::class);

        $generated->eval();
        $proxyClass = $generated->getClassName();
        $proxy = new $proxyClass($executorFactory);

        $this->expectException(\kuiper\rpc\exception\RpcResponseException::class);
        $proxy->getOrder('ORD-001');
    }
}
