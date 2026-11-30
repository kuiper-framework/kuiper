<?php

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace kuiper\resilience\tests\middleware;

use kuiper\event\NullEventDispatcher;
use kuiper\helper\Config;
use kuiper\resilience\core\SimpleCounterFactory;
use kuiper\resilience\middleware\Retry as RetryMiddleware;
use kuiper\resilience\retry\Retry;
use kuiper\resilience\retry\RetryFactory;
use kuiper\resilience\retry\RetryFactoryImpl;
use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\RpcResponse;
use kuiper\rpc\message\RpcResponseInterface;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\RpcRequestHandlerInterface;
use PHPUnit\Framework\TestCase;

class RetryTest extends TestCase
{
    private function createRequest(): RpcRequest
    {
        return new RpcRequest(new RpcMethod(
            'demo.DemoService',
            new ServiceLocatorImpl('DemoService', 'demo', '1.0'),
            'hello',
            []
        ));
    }

    private function createHandler(RpcResponseInterface $response): RpcRequestHandlerInterface
    {
        $handler = $this->createMock(RpcRequestHandlerInterface::class);
        $handler->method('handle')->willReturn($response);

        return $handler;
    }

    public function testRetriesByServiceAndMethodName(): void
    {
        $request = $this->createRequest();
        $response = $this->createMock(RpcResponseInterface::class);
        $handler = $this->createHandler($response);

        $retry = $this->createMock(Retry::class);
        $factory = $this->createMock(RetryFactory::class);
        // 重试器按「服务名::方法名」区分
        $factory->expects($this->once())
            ->method('create')
            ->with('DemoService::hello')
            ->willReturn($retry);
        $retry->expects($this->once())
            ->method('call')
            ->with([$handler, 'handle'], $request)
            ->willReturn($response);

        $middleware = new RetryMiddleware($factory);
        $this->assertSame($response, $middleware->process($request, $handler));
    }

    public function testThrowsWhenRetryReturnsNonResponse(): void
    {
        $request = $this->createRequest();
        $handler = $this->createHandler($this->createMock(RpcResponseInterface::class));

        $retry = $this->createMock(Retry::class);
        $retry->method('call')->willReturn('not-a-response');
        $factory = $this->createMock(RetryFactory::class);
        $factory->method('create')->willReturn($retry);

        $middleware = new RetryMiddleware($factory);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Retry middleware expected an RPC response');
        $middleware->process($request, $handler);
    }

    public function testPropagatesLastExceptionWhenAttemptsExhausted(): void
    {
        $request = $this->createRequest();
        $handler = $this->createMock(RpcRequestHandlerInterface::class);
        $handler->method('handle')->willThrowException(new \RuntimeException('boom'));

        $retry = $this->createMock(Retry::class);
        $retry->method('call')->willThrowException(new \RuntimeException('boom'));
        $factory = $this->createMock(RetryFactory::class);
        $factory->method('create')->willReturn($retry);

        $middleware = new RetryMiddleware($factory);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('boom');
        $middleware->process($request, $handler);
    }

    /**
     * 与真实 RetryFactoryImpl 组合：处理器连续失败后重试成功.
     */
    public function testRetriesRealHandlerUntilSuccess(): void
    {
        $factory = new RetryFactoryImpl(
            Config::create([
                'application' => [
                    'resilience' => [
                        'retry' => [
                            'default' => ['max_attempts' => 3, 'wait_duration' => 0, 'jitter' => 0],
                        ],
                    ],
                ],
            ]),
            new SimpleCounterFactory(),
            new NullEventDispatcher(),
            null,
            []
        );

        $request = $this->createRequest();
        $response = new RpcResponse($request);
        $calls = 0;
        $handler = $this->createMock(RpcRequestHandlerInterface::class);
        $handler->expects($this->exactly(3))
            ->method('handle')
            ->willReturnCallback(static function () use (&$calls, $response): RpcResponseInterface {
                ++$calls;
                if ($calls < 3) {
                    throw new \RuntimeException('transient');
                }

                return $response;
            });

        $middleware = new RetryMiddleware($factory);
        $this->assertSame($response, $middleware->process($request, $handler));
        $this->assertSame(3, $calls);
    }
}
