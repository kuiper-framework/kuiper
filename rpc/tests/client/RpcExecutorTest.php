<?php

declare(strict_types=1);

namespace kuiper\rpc\client\tests;

use kuiper\rpc\client\RequestHandlerInterface;
use kuiper\rpc\client\RpcExecutor;
use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\RpcResponse;
use kuiper\rpc\message\ServiceLocatorImpl;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;

class RpcExecutorTest extends TestCase
{
    private RequestHandlerInterface&MockObject $handler;
    private RpcRequest $request;

    protected function setUp(): void
    {
        $this->handler = $this->createMock(RequestHandlerInterface::class);
        $serviceLocator = new ServiceLocatorImpl('UserService', 'App\\Services', '1.0');
        $rpcMethod = new RpcMethod('UserService', $serviceLocator, 'getUser', [1]);
        $this->request = new RpcRequest($rpcMethod);
    }

    public function testExecuteReturnsResultValue(): void
    {
        $rpcMethod = $this->request->getRpcMethod()->withResult(['test-result']);
        $response = new RpcResponse(
            new RpcRequest($rpcMethod),
            ['test-result']
        );

        $this->handler->expects($this->once())
            ->method('handle')
            ->willReturn($response);

        $executor = new RpcExecutor($this->handler, $this->request);
        $result = $executor->execute();

        $this->assertEquals('test-result', $result);
    }

    public function testExecuteReturnsNullWhenResultEmpty(): void
    {
        $rpcMethod = $this->request->getRpcMethod()->withResult([]);
        $response = new RpcResponse(
            new RpcRequest($rpcMethod),
            []
        );

        $this->handler->expects($this->once())
            ->method('handle')
            ->willReturn($response);

        $executor = new RpcExecutor($this->handler, $this->request);
        $result = $executor->execute();

        $this->assertNull($result);
    }

    public function testExecuteThrowsOnError(): void
    {
        $error = new \RuntimeException('rpc error');
        $response = new RpcResponse($this->request, [], $error);

        $this->handler->expects($this->once())
            ->method('handle')
            ->willReturn($response);

        $executor = new RpcExecutor($this->handler, $this->request);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('rpc error');
        $executor->execute();
    }

    public function testExecuteUsesMiddlewareStack(): void
    {
        $rpcMethod = $this->request->getRpcMethod()->withResult(['with-middleware']);
        $response = new RpcResponse(
            new RpcRequest($rpcMethod),
            ['with-middleware']
        );

        $this->handler->expects($this->once())
            ->method('handle')
            ->willReturn($response);

        $executor = new RpcExecutor($this->handler, $this->request, []);
        $result = $executor->execute();

        $this->assertEquals('with-middleware', $result);
    }
}
