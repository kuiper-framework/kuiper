<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\codec;

use kuiper\rpc\codec\TcpJsonRpcCodec;
use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\RpcResponse;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\transporter\message\TcpTransportRequest;
use kuiper\rpc\transporter\message\TcpTransportResponse;
use PHPUnit\Framework\TestCase;

class TcpJsonRpcCodecTest extends TestCase
{
    private TcpJsonRpcCodec $codec;

    protected function setUp(): void
    {
        $this->codec = new TcpJsonRpcCodec();
    }

    public function testSupports(): void
    {
        $this->assertTrue($this->codec->supports('tcp', 'jsonrpc'));
        $this->assertFalse($this->codec->supports('http', 'jsonrpc'));
        $this->assertFalse($this->codec->supports('tcp', 'hessian'));
    }

    public function testEncodeRpcRequest(): void
    {
        $serviceLocator = new ServiceLocatorImpl('order.OrderService', 'order', '1.0.0');
        $rpcMethod = new RpcMethod('order.OrderService', $serviceLocator, 'createOrder', ['items' => []]);
        $request = new RpcRequest($rpcMethod);

        $transportRequest = $this->codec->encodeRequest($request);

        $this->assertInstanceOf(TcpTransportRequest::class, $transportRequest);

        $data = json_decode($transportRequest->getContent(), true);
        $this->assertEquals('2.0', $data['jsonrpc']);
        $this->assertEquals('order.OrderService.createOrder', $data['method']);
        $this->assertEquals(['items' => []], $data['params']);
    }

    public function testEncodeRpcResponse(): void
    {
        $serviceLocator = new ServiceLocatorImpl('order.OrderService', 'order', '1.0.0');
        $rpcMethod = new RpcMethod('order.OrderService', $serviceLocator, 'createOrder', []);
        $request = new RpcRequest($rpcMethod);
        $response = new RpcResponse($request, ['message' => 'hello']);

        $transportResponse = $this->codec->encodeResponse($response);

        $this->assertInstanceOf(TcpTransportResponse::class, $transportResponse);

        $data = json_decode($transportResponse->getContent(), true);
        $this->assertEquals('2.0', $data['jsonrpc']);
        $this->assertEquals(['message' => 'hello'], $data['result']);
    }

    public function testEncodeErrorResponse(): void
    {
        $serviceLocator = new ServiceLocatorImpl('order.OrderService', 'order', '1.0.0');
        $rpcMethod = new RpcMethod('order.OrderService', $serviceLocator, 'createOrder', []);
        $request = new RpcRequest($rpcMethod);
        $response = new RpcResponse($request, [], new \Exception('server error'));

        $transportResponse = $this->codec->encodeResponse($response);

        $data = json_decode($transportResponse->getContent(), true);
        $this->assertArrayHasKey('error', $data);
        $this->assertEquals(-32603, $data['error']['code']);
    }

    public function testDecodeRpcRequest(): void
    {
        $transportRequest = new TcpTransportRequest(
            '{"jsonrpc":"2.0","method":"order.createOrder","params":{"items":[]},"id":1}'
        );

        $rpcRequest = $this->codec->decodeRequest($transportRequest);

        $this->assertInstanceOf(\kuiper\rpc\message\RpcRequestInterface::class, $rpcRequest);
        $method = $rpcRequest->getRpcMethod();
        // 客户端只发送服务名，命名空间不在线上传输
        $this->assertEquals('order', $method->getServiceLocator()->getName());
        $this->assertEquals('', $method->getServiceLocator()->getNamespace());
        $this->assertEquals('createOrder', $method->getMethodName());
    }

    public function testDecodeRpcResponse(): void
    {
        $transportResponse = new TcpTransportResponse(
            '{"jsonrpc":"2.0","result":{"message":"ok"},"id":1}'
        );

        $serviceLocator = new ServiceLocatorImpl('order.OrderService', 'order', '1.0.0');
        $rpcMethod = new RpcMethod('order.OrderService', $serviceLocator, 'createOrder', []);
        $request = new RpcRequest($rpcMethod);

        $rpcResponse = $this->codec->decodeResponse($transportResponse, $request);

        $this->assertInstanceOf(\kuiper\rpc\message\RpcResponseInterface::class, $rpcResponse);
        $this->assertEquals(['message' => 'ok'], $rpcResponse->getResult());
        $this->assertNull($rpcResponse->getError());
    }

    public function testDecodeErrorResponse(): void
    {
        $transportResponse = new TcpTransportResponse(
            '{"jsonrpc":"2.0","error":{"code":-32600,"message":"Invalid Request"},"id":1}'
        );

        $serviceLocator = new ServiceLocatorImpl('order.OrderService', 'order', '1.0.0');
        $rpcMethod = new RpcMethod('order.OrderService', $serviceLocator, 'createOrder', []);
        $request = new RpcRequest($rpcMethod);

        $rpcResponse = $this->codec->decodeResponse($transportResponse, $request);

        $this->assertNotNull($rpcResponse->getError());
    }

    public function testRoundTrip(): void
    {
        $serviceLocator = new ServiceLocatorImpl('order.OrderService', 'order', '1.0.0');
        $rpcMethod = new RpcMethod('order.OrderService', $serviceLocator, 'createOrder', ['items' => []]);
        $request = new RpcRequest($rpcMethod);

        $transportRequest = $this->codec->encodeRequest($request);
        $decodedRequest = $this->codec->decodeRequest($transportRequest);

        $this->assertEquals('createOrder', $decodedRequest->getRpcMethod()->getMethodName());
        $this->assertEquals(['items' => []], $decodedRequest->getRpcMethod()->getArguments());
    }
}
