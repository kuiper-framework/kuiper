<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\client\middleware;

use kuiper\rpc\client\middleware\CircuitBreaker;
use kuiper\rpc\client\RequestHandlerInterface;
use kuiper\rpc\exception\ConnectionException;
use kuiper\rpc\exception\RequestException;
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
        $transporter = new \kuiper\rpc\transporter\GuzzleHttpTransporter(new \GuzzleHttp\Client());
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->exactly(3))
            ->method('handle')
            ->willReturnCallback(function () use (&$failureCount, $transporter) {
                ++$failureCount;
                // 原用例抛 RuntimeException 并断言计入熔断，固化了「业务异常也计熔断」的缺陷：
                // 只有传输层异常（ConnectionException/RequestException）应打开熔断
                throw new ConnectionException($transporter, 'connection refused');
            });

        $breaker = new CircuitBreaker('UserService', 3, 30);

        for ($i = 0; $i < 3; ++$i) {
            try {
                $breaker->process($this->request, $handler);
            } catch (ConnectionException $e) {
                $this->assertEquals('connection refused', $e->getMessage());
            }
        }

        $this->assertEquals(3, $failureCount);
        // 熔断打开后的拒绝是 RuntimeException（消息区分于传输层异常）
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Circuit breaker open for UserService');
        $breaker->process($this->request, $handler);
    }

    public function testBusinessExceptionDoesNotTripCircuit(): void
    {
        // 业务异常（如服务端返回错误包装的 RpcResponseException）不应累计打开熔断
        $callCount = 0;
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->method('handle')
            ->willReturnCallback(function () use (&$callCount) {
                ++$callCount;
                throw new \RuntimeException('business failure: invalid order');
            });

        $breaker = new CircuitBreaker('UserService', 1, 30);

        for ($i = 0; $i < 3; ++$i) {
            try {
                $breaker->process($this->request, $handler);
                self::fail('expected the business exception to propagate');
            } catch (\RuntimeException $e) {
                $this->assertSame('business failure: invalid order', $e->getMessage());
            }
        }

        $this->assertSame(3, $callCount);
        $this->assertSame(CircuitBreaker::STATE_CLOSED, $breaker->getState());
    }

    public function testTransportExceptionCountsTowardOpening(): void
    {
        // RequestException（Guzzle 请求失败的包装）属于传输层，应计入熔断
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->exactly(1))
            ->method('handle')
            ->willThrowException(new RequestException(new \kuiper\rpc\transporter\GuzzleHttpTransporter(new \GuzzleHttp\Client()), 'guzzle transfer error'));

        $breaker = new CircuitBreaker('UserService', 1, 30);

        try {
            $breaker->process($this->request, $handler);
            self::fail('expected RequestException to propagate');
        } catch (RequestException) {
        }

        $this->assertSame(CircuitBreaker::STATE_OPEN, $breaker->getState());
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
