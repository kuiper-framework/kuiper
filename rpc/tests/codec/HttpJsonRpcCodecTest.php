<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\codec;

use kuiper\rpc\codec\HttpJsonRpcCodec;
use kuiper\rpc\exception\JsonRpcServerException;
use kuiper\rpc\JsonRpcErrorCode;
use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\RpcResponse;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\transporter\Endpoint;
use kuiper\rpc\transporter\message\HttpTransportRequest;
use kuiper\rpc\transporter\message\HttpTransportResponse;
use PHPUnit\Framework\TestCase;

class HttpJsonRpcCodecTest extends TestCase
{
    private HttpJsonRpcCodec $codec;

    protected function setUp(): void
    {
        $this->codec = new HttpJsonRpcCodec();
    }

    public function testSupports(): void
    {
        $this->assertTrue($this->codec->supports('http', 'jsonrpc'));
        $this->assertFalse($this->codec->supports('tcp', 'jsonrpc'));
        $this->assertFalse($this->codec->supports('http', 'hessian'));
    }

    public function testEncodeRpcRequest(): void
    {
        $serviceLocator = new ServiceLocatorImpl('order.OrderService', 'order', '1.0.0');
        $rpcMethod = new RpcMethod('order.OrderService', $serviceLocator, 'createOrder', ['items' => []]);
        $request = new RpcRequest($rpcMethod, [], new Endpoint('http', '127.0.0.1', 8080));

        $transportRequest = $this->codec->encodeRequest($request);

        $this->assertInstanceOf(HttpTransportRequest::class, $transportRequest);
        $this->assertEquals('POST', $transportRequest->getMethod());
        $this->assertEquals('http://127.0.0.1:8080', $transportRequest->getUri());
        $this->assertEquals('application/json', $transportRequest->getHeaders()['Content-Type']);

        $data = json_decode($transportRequest->getContent(), true);
        $this->assertEquals('2.0', $data['jsonrpc']);
        $this->assertEquals('order.OrderService.createOrder', $data['method']);
        $this->assertEquals(['items' => []], $data['params']);
    }

    public function testRequestUrlComesFromEndpoint(): void
    {
        $serviceLocator = new ServiceLocatorImpl('order.OrderService', 'order', '1.0.0');
        $request = new RpcRequest(
            new RpcMethod('order.OrderService', $serviceLocator, 'createOrder', []),
            [],
            Endpoint::fromString('https://127.0.0.1:18443/rpc')
        );

        // 请求 URL 的 scheme、host、port、path 都来自 endpoint
        $this->assertSame('https://127.0.0.1:18443/rpc', $this->codec->encodeRequest($request)->getUri());
        $this->assertTrue($this->codec->supports('https', 'jsonrpc'));
    }

    public function testEncodeRpcResponse(): void
    {
        $serviceLocator = new ServiceLocatorImpl('order.OrderService', 'order', '1.0.0');
        $rpcMethod = new RpcMethod('order.OrderService', $serviceLocator, 'createOrder', []);
        $request = new RpcRequest($rpcMethod);
        $response = new RpcResponse($request, ['message' => 'hello']);

        $transportResponse = $this->codec->encodeResponse($response);

        $this->assertInstanceOf(HttpTransportResponse::class, $transportResponse);
        $this->assertEquals(200, $transportResponse->getStatusCode());
        $this->assertEquals('application/json', $transportResponse->getHeaders()['Content-Type']);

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
        $this->assertEquals('server error', $data['error']['message']);
    }

    public function testEncodeErrorResponseCarriesErrorData(): void
    {
        // 限流的 retry_after 等信息通过 error.data 输出，客户端才能正确退避
        $serviceLocator = new ServiceLocatorImpl('order.OrderService', 'order', '1.0.0');
        $rpcMethod = new RpcMethod('order.OrderService', $serviceLocator, 'createOrder', []);
        $request = new RpcRequest($rpcMethod);
        $response = new RpcResponse($request, [], new JsonRpcServerException(
            JsonRpcErrorCode::RATE_LIMITED,
            'too many requests',
            null,
            ['retry_after' => 5]
        ));

        $transportResponse = $this->codec->encodeResponse($response);

        $data = json_decode($transportResponse->getContent(), true);
        $this->assertSame(-32001, $data['error']['code']);
        $this->assertSame(['retry_after' => 5], $data['error']['data']);
    }

    public function testDecodeRpcRequest(): void
    {
        $transportRequest = new HttpTransportRequest(
            'http://127.0.0.1:8080',
            'POST',
            '{"jsonrpc":"2.0","method":"order.createOrder","params":{"items":[]},"id":1}',
            ['Content-Type' => 'application/json']
        );

        $rpcRequest = $this->codec->decodeRequest($transportRequest);

        $this->assertInstanceOf(\kuiper\rpc\message\RpcRequestInterface::class, $rpcRequest);
        $method = $rpcRequest->getRpcMethod();
        // 客户端只发送服务名，命名空间不在线上传输
        $this->assertEquals('order', $method->getServiceLocator()->getName());
        $this->assertEquals('', $method->getServiceLocator()->getNamespace());
        $this->assertEquals('createOrder', $method->getMethodName());
        $this->assertEquals(['items' => []], $method->getArguments());
    }

    public function testDecodeRpcResponse(): void
    {
        $transportResponse = new HttpTransportResponse(
            200,
            '{"jsonrpc":"2.0","result":{"message":"ok"},"id":1}',
            ['Content-Type' => 'application/json']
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
        $transportResponse = new HttpTransportResponse(
            200,
            '{"jsonrpc":"2.0","error":{"code":-32600,"message":"Invalid Request"},"id":1}',
            ['Content-Type' => 'application/json']
        );

        $serviceLocator = new ServiceLocatorImpl('order.OrderService', 'order', '1.0.0');
        $rpcMethod = new RpcMethod('order.OrderService', $serviceLocator, 'createOrder', []);
        $request = new RpcRequest($rpcMethod);

        $rpcResponse = $this->codec->decodeResponse($transportResponse, $request);

        $this->assertInstanceOf(\kuiper\rpc\message\RpcResponseInterface::class, $rpcResponse);
        $this->assertEquals([], $rpcResponse->getResult());
        $this->assertNotNull($rpcResponse->getError());
    }

    public function testDecodeResponseWithoutRequestThrows(): void
    {
        $transportResponse = new HttpTransportResponse(
            200,
            '{"jsonrpc":"2.0","result":{}}',
            ['Content-Type' => 'application/json']
        );

        $this->expectException(\InvalidArgumentException::class);
        $this->codec->decodeResponse($transportResponse);
    }

    public function testEncodeRequestPropagatesTraceHeaders(): void
    {
        $serviceLocator = new ServiceLocatorImpl('order.OrderService', 'order', '1.0.0');
        $request = new RpcRequest(
            new RpcMethod('order.OrderService', $serviceLocator, 'createOrder', []),
            [],
            Endpoint::fromString('http://127.0.0.1:8080')
        );
        // 埋点中间件把 traceparent 写进 RpcRequest attribute，
        // codec 必须把它搬到 HTTP header 才能跨进程传播
        $request = $request
            ->withAttribute('traceparent', '00-11111111111111111111111111111111-2222222222222222-01')
            ->withAttribute('jsonrpc.id', 'kuiper_rpc_1');

        $transportRequest = $this->codec->encodeRequest($request);

        $headers = $transportRequest->getHeaders();
        $this->assertSame(
            '00-11111111111111111111111111111111-2222222222222222-01',
            $headers['traceparent']
        );
        // 非传播头的 attribute（如 jsonrpc.id）不能混进 HTTP header
        $this->assertArrayNotHasKey('jsonrpc.id', $headers);
    }

    public function testDecodeRequestExtractsTraceHeaders(): void
    {
        $transportRequest = new HttpTransportRequest(
            'http://127.0.0.1:8080',
            'POST',
            '{"jsonrpc":"2.0","method":"order.createOrder","params":[],"id":1}',
            [
                'Content-Type' => 'application/json',
                'traceparent' => '00-11111111111111111111111111111111-2222222222222222-01',
                'X-Custom' => 'keep-out',
            ]
        );

        $rpcRequest = $this->codec->decodeRequest($transportRequest);

        // 传播头进 RpcRequest attribute，供服务端埋点中间件提取；
        // 其他 header 不进 attribute
        $this->assertSame(
            '00-11111111111111111111111111111111-2222222222222222-01',
            $rpcRequest->getAttribute('traceparent')
        );
        $this->assertNull($rpcRequest->getAttribute('X-Custom'));
    }
}
