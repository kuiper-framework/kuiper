<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\client\middleware;

use kuiper\rpc\client\middleware\NormalizeArguments;
use kuiper\rpc\client\RequestHandlerInterface;
use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\RpcResponse;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\serializer\NormalizerInterface;
use PHPUnit\Framework\TestCase;

class NormalizeArgumentsTest extends TestCase
{
    private RpcRequest $request;
    private ServiceLocatorImpl $serviceLocator;

    protected function setUp(): void
    {
        $this->serviceLocator = new ServiceLocatorImpl('UserService', 'App', '1.0');
        $rpcMethod = new RpcMethod('UserService', $this->serviceLocator, 'getUser', ['id' => 1]);
        $this->request = new RpcRequest($rpcMethod);
    }

    public function testNormalizesArguments(): void
    {
        $normalizer = $this->createMock(NormalizerInterface::class);
        $normalizer->expects($this->once())
            ->method('normalize')
            ->with(['id' => 1])
            ->willReturn(['id' => 1, '_normalized' => true]);

        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->once())
            ->method('handle')
            ->willReturnCallback(function (RpcRequest $req) {
                $this->assertEquals(
                    ['id' => 1, '_normalized' => true],
                    $req->getRpcMethod()->getArguments()
                );

                return new RpcResponse($this->request, ['success' => true]);
            });

        $middleware = new NormalizeArguments($normalizer);
        $middleware->process($this->request, $handler);
    }

    public function testPassesThroughWhenNoChange(): void
    {
        $normalizer = $this->createMock(NormalizerInterface::class);
        $normalizer->expects($this->once())
            ->method('normalize')
            ->willReturn(['id' => 1]);

        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->once())
            ->method('handle')
            ->willReturn(new RpcResponse($this->request, ['success' => true]));

        $middleware = new NormalizeArguments($normalizer);
        $middleware->process($this->request, $handler);
    }

    public function testPassesThroughWhenNormalizerIsNull(): void
    {
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->once())
            ->method('handle')
            ->willReturn(new RpcResponse($this->request, ['success' => true]));

        $middleware = new NormalizeArguments(null);
        $middleware->process($this->request, $handler);
    }
}
