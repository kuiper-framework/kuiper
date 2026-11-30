<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\client\middleware;

use kuiper\rpc\client\middleware\CircuitBreaker;
use kuiper\rpc\client\RequestHandlerInterface;
use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\RpcResponse;
use kuiper\rpc\message\ServiceLocatorImpl;
use PHPUnit\Framework\TestCase;

class CircuitBreakerTest extends TestCase
{
    private RpcRequest $request;

    protected function setUp(): void
    {
        $serviceLocator = new ServiceLocatorImpl('UserService', 'App', '1.0');
        $rpcMethod = new RpcMethod('UserService', $serviceLocator, 'getUser', []);
        $this->request = new RpcRequest($rpcMethod);
    }

    public function testOpensAfterFailureThreshold(): void
    {
        $failureCount = 0;
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->exactly(3))
            ->method('handle')
            ->willReturnCallback(function () use (&$failureCount) {
                $failureCount++;
                throw new \RuntimeException('service error');
            });

        $breaker = new CircuitBreaker('UserService', 3, 30);

        for ($i = 0; $i < 3; $i++) {
            try {
                $breaker->process($this->request, $handler);
            } catch (\RuntimeException $e) {
                $this->assertEquals('service error', $e->getMessage());
            }
        }

        $this->assertEquals(3, $failureCount);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Circuit breaker open for UserService');
        $breaker->process($this->request, $handler);
    }

    public function testPassesThroughOnSuccess(): void
    {
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->once())
            ->method('handle')
            ->willReturn(new RpcResponse($this->request, ['success' => true]));

        $breaker = new CircuitBreaker('UserService', 3, 30);
        $response = $breaker->process($this->request, $handler);

        $this->assertEquals(['success' => true], $response->getResult());
    }
}
