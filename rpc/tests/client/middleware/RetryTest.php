<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\client\middleware;

use kuiper\rpc\client\middleware\Retry;
use kuiper\rpc\client\RequestHandlerInterface;
use kuiper\rpc\exception\ConnectionException;
use kuiper\rpc\exception\RequestException;
use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\RpcResponse;
use kuiper\rpc\message\ServiceLocatorImpl;
use PHPUnit\Framework\TestCase;

class RetryTest extends TestCase
{
    private RpcRequest $request;

    protected function setUp(): void
    {
        $serviceLocator = new ServiceLocatorImpl('UserService', 'App', '1.0');
        $rpcMethod = new RpcMethod('UserService', $serviceLocator, 'getUser', []);
        $this->request = new RpcRequest($rpcMethod);
    }

    public function testRetriesOnConnectionException(): void
    {
        $mockTransporter = $this->createMock(\kuiper\rpc\transporter\TransporterInterface::class);
        $attemptCount = 0;

        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->exactly(3))
            ->method('handle')
            ->willReturnCallback(function () use (&$attemptCount, $mockTransporter) {
                ++$attemptCount;
                if ($attemptCount < 3) {
                    throw new ConnectionException($mockTransporter, 'connection failed');
                }

                return new RpcResponse($this->request, ['success' => true]);
            });

        $retry = new Retry(3, 1, ['*']);
        $response = $retry->process($this->request, $handler);

        $this->assertEquals(['success' => true], $response->getResult());
        $this->assertEquals(3, $attemptCount);
    }

    public function testRetriesOnRequestException(): void
    {
        $mockTransporter = $this->createMock(\kuiper\rpc\transporter\TransporterInterface::class);
        $attemptCount = 0;

        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->exactly(3))
            ->method('handle')
            ->willReturnCallback(function () use (&$attemptCount, $mockTransporter) {
                ++$attemptCount;
                if ($attemptCount < 3) {
                    throw new RequestException($mockTransporter, 'request failed');
                }

                return new RpcResponse($this->request, ['success' => true]);
            });

        $retry = new Retry(3, 1, ['*']);
        $response = $retry->process($this->request, $handler);

        $this->assertEquals(['success' => true], $response->getResult());
    }

    public function testThrowsWhenAllAttemptsFail(): void
    {
        $mockTransporter = $this->createMock(\kuiper\rpc\transporter\TransporterInterface::class);

        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->exactly(3))
            ->method('handle')
            ->willThrowException(new ConnectionException($mockTransporter, 'always fails'));

        $retry = new Retry(3, 1, ['*']);

        $this->expectException(ConnectionException::class);
        $retry->process($this->request, $handler);
    }

    public function testPassesThroughWithoutRetryOnSuccess(): void
    {
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->once())
            ->method('handle')
            ->willReturn(new RpcResponse($this->request, ['success' => true]));

        $retry = new Retry(3, 1, ['*']);
        $response = $retry->process($this->request, $handler);

        $this->assertEquals(['success' => true], $response->getResult());
    }

    public function testDoesNotRetryByDefault(): void
    {
        // 旧默认 idempotentPatterns=['*'] 会重试所有方法（含非幂等写操作），
        // 连接异常下可能重复下单/扣款，固化了危险默认值；现在默认不重试
        $mockTransporter = $this->createMock(\kuiper\rpc\transporter\TransporterInterface::class);

        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->once())
            ->method('handle')
            ->willThrowException(new ConnectionException($mockTransporter, 'connection failed'));

        $retry = new Retry(3, 1);

        $this->expectException(ConnectionException::class);
        $retry->process($this->request, $handler);
    }

    public function testUsesInjectedSleepCallback(): void
    {
        // usleep() 在 Swoole 协程环境会阻塞整个 worker；sleep 回调支持注入
        $mockTransporter = $this->createMock(\kuiper\rpc\transporter\TransporterInterface::class);
        $sleeps = [];

        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->exactly(2))
            ->method('handle')
            ->willReturnCallback(static function () use ($mockTransporter): void {
                throw new ConnectionException($mockTransporter, 'connection failed');
            });

        $retry = new Retry(2, 50, ['*'], function (float $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        });

        try {
            $retry->process($this->request, $handler);
            self::fail('expected ConnectionException');
        } catch (ConnectionException) {
        }

        $this->assertSame([0.05], $sleeps);
    }
}
