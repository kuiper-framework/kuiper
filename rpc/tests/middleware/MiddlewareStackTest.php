<?php

declare(strict_types=1);

namespace kuiper\rpc\middleware\tests;

use kuiper\rpc\client\middleware\MiddlewareInterface;
use kuiper\rpc\client\RequestHandlerInterface;
use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\RpcResponse;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\middleware\DelegateRequestHandler;
use kuiper\rpc\middleware\MiddlewareStack;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;

class MiddlewareStackTest extends TestCase
{
    private RequestHandlerInterface&MockObject $finalHandler;
    private RpcRequest $request;

    protected function setUp(): void
    {
        $this->finalHandler = $this->createMock(RequestHandlerInterface::class);
        $serviceLocator = new ServiceLocatorImpl('UserService', 'App\\Services', '1.0');
        $rpcMethod = new RpcMethod('UserService', $serviceLocator, 'getUser', [1]);
        $this->request = new RpcRequest($rpcMethod);
    }

    public function testMiddlewareExecutedInOrder(): void
    {
        $callOrder = [];

        $middleware1 = $this->createMiddleware(function ($req, $handler) use (&$callOrder) {
            $callOrder[] = 'middleware1-before';
            $result = $handler->handle($req);
            $callOrder[] = 'middleware1-after';

            return $result;
        });

        $middleware2 = $this->createMiddleware(function ($req, $handler) use (&$callOrder) {
            $callOrder[] = 'middleware2-before';
            $result = $handler->handle($req);
            $callOrder[] = 'middleware2-after';

            return $result;
        });

        $this->finalHandler->expects($this->once())
            ->method('handle')
            ->willReturnCallback(function ($req) use (&$callOrder) {
                $callOrder[] = 'final-handler';

                return new RpcResponse($req, ['ok' => true]);
            });

        $stack = new MiddlewareStack([$middleware1, $middleware2], $this->finalHandler);
        $stack->handle($this->request);

        $this->assertEquals([
            'middleware1-before',
            'middleware2-before',
            'final-handler',
            'middleware2-after',
            'middleware1-after',
        ], $callOrder);
    }

    public function testNoMiddlewaresCallsFinalHandlerDirectly(): void
    {
        $this->finalHandler->expects($this->once())
            ->method('handle')
            ->willReturn(new RpcResponse($this->request, ['result' => true]));

        $stack = new MiddlewareStack([], $this->finalHandler);
        $response = $stack->handle($this->request);

        $this->assertEquals(['result' => true], $response->getResult());
    }

    public function testDelegateRequestHandlerPassesRequestToNext(): void
    {
        $receivedRequests = [];

        $middleware = $this->createMiddleware(function ($req, $handler) use (&$receivedRequests) {
            $receivedRequests[] = $req;

            return $handler->handle($req);
        });

        $this->finalHandler->expects($this->once())
            ->method('handle')
            ->willReturn(new RpcResponse($this->request, []));

        $stack = new MiddlewareStack([$middleware], $this->finalHandler);
        $stack->handle($this->request);

        $this->assertCount(1, $receivedRequests);
        $this->assertSame($this->request, $receivedRequests[0]);
    }

    private function createMiddleware(callable $callback): MiddlewareInterface&MockObject
    {
        $middleware = $this->createMock(MiddlewareInterface::class);
        $middleware->method('process')
            ->willReturnCallback(function ($request, $handler) use ($callback) {
                return $callback($request, $handler);
            });

        return $middleware;
    }
}
