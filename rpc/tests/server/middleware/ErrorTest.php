<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\server\middleware;

use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\RpcResponse;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\server\middleware\Error;
use kuiper\rpc\server\middleware\fixtures\RecordingHandler;
use kuiper\rpc\server\DefaultRpcServerResponseFactory;
use PHPUnit\Framework\TestCase;

class ErrorTest extends TestCase
{
    private RpcRequest $request;

    protected function setUp(): void
    {
        $serviceLocator = new ServiceLocatorImpl('UserService', 'App\\Services', '1.0');
        $rpcMethod = new RpcMethod('UserService', $serviceLocator, 'getUser', []);
        $this->request = new RpcRequest($rpcMethod);
    }

    public function testPassesThroughSuccessfulResponse(): void
    {
        $middleware = new Error(new DefaultRpcServerResponseFactory());

        $response = $middleware->process($this->request, new RecordingHandler());

        $this->assertSame(['ok' => true], $response->getResult());
        $this->assertNull($response->getError());
    }

    public function testConvertsExceptionToErrorResponse(): void
    {
        $middleware = new Error(new DefaultRpcServerResponseFactory());

        $handler = new RecordingHandler(static function ($request): RpcResponse {
            throw new \RuntimeException('boom');
        });

        $response = $middleware->process($this->request, $handler);

        $this->assertInstanceOf(\RuntimeException::class, $response->getError());
        $this->assertSame('boom', $response->getError()->getMessage());
        $this->assertSame([], $response->getResult());
        $this->assertSame($this->request, $response->getRequest());
    }
}
