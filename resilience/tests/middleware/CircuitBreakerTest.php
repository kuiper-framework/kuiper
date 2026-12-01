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
use kuiper\resilience\circuitbreaker\CircuitBreaker;
use kuiper\resilience\circuitbreaker\CircuitBreakerFactoryImpl;
use kuiper\resilience\circuitbreaker\exception\CallNotPermittedException;
use kuiper\resilience\circuitbreaker\InMemoryStateStore;
use kuiper\resilience\core\MetricsFactoryImpl;
use kuiper\resilience\core\MockClock;
use kuiper\resilience\core\SimpleCounterFactory;
use kuiper\resilience\middleware\CircuitBreaker as CircuitBreakerMiddleware;
use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\RpcResponseInterface;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\RpcRequestHandlerInterface;
use PHPUnit\Framework\TestCase;

class CircuitBreakerTest extends TestCase
{
    private function createRequest(string $service = 'DemoService'): RpcRequest
    {
        return new RpcRequest(new RpcMethod(
            $service,
            new ServiceLocatorImpl($service, 'demo', '1.0'),
            'hello',
            []
        ));
    }

    private function createHandler(): RpcRequestHandlerInterface
    {
        $response = $this->createMock(RpcResponseInterface::class);
        $handler = $this->createMock(RpcRequestHandlerInterface::class);
        $handler->method('handle')->willReturn($response);

        return $handler;
    }

    private function createFactory(?array $options = []): CircuitBreakerFactoryImpl
    {
        return new CircuitBreakerFactoryImpl(
            new InMemoryStateStore(new MockClock()),
            new SimpleCounterFactory(),
            new MetricsFactoryImpl(new MockClock(), new SimpleCounterFactory()),
            new NullEventDispatcher(),
            [] === $options ? null : Config::create(['application' => ['resilience' => ['circuitbreaker' => $options]]])
        );
    }

    public function testCreatesBreakerByServiceName(): void
    {
        $factory = $this->createMock(\kuiper\resilience\circuitbreaker\CircuitBreakerFactory::class);
        $breaker = $this->createMock(CircuitBreaker::class);
        $request = $this->createRequest();
        $response = $this->createMock(RpcResponseInterface::class);
        $handler = $this->createHandler();

        // 熔断器按服务名区分（不带方法名）
        $factory->expects($this->once())
            ->method('create')
            ->with('DemoService')
            ->willReturn($breaker);
        $breaker->expects($this->once())
            ->method('call')
            ->with([$handler, 'handle'], $request)
            ->willReturn($response);

        $middleware = new CircuitBreakerMiddleware($factory);
        $this->assertSame($response, $middleware->process($request, $handler));
    }

    public function testThrowsWhenBreakerReturnsNonResponse(): void
    {
        $factory = $this->createMock(\kuiper\resilience\circuitbreaker\CircuitBreakerFactory::class);
        $breaker = $this->createMock(CircuitBreaker::class);
        $breaker->method('call')->willReturn('not-a-response');

        $factory->method('create')->willReturn($breaker);

        $middleware = new CircuitBreakerMiddleware($factory);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Circuit breaker middleware expected an RPC response');
        $middleware->process($this->createRequest(), $this->createHandler());
    }

    /**
     * 与真实熔断器组合：连续失败触发熔断后，后续调用直接拒绝.
     */
    public function testOpensCircuitAfterConsecutiveFailures(): void
    {
        $factory = $this->createFactory([
            'default' => [
                'failure_rate_threshold' => 50.0,
                'minimum_number_of_calls' => 4,
                'sliding_window_size' => 4,
                'sliding_window_type' => 'count_based',
                // 原断言用的键名 wait_duration_in_open_state 不是合法配置键，
                // 一直被工厂静默忽略、熔断器实际使用默认等待时长；修正为
                // wait_interval_in_open_state（单位毫秒），unknown key 现在会抛异常
                'wait_interval_in_open_state' => 1000,
            ],
        ]);

        $middleware = new CircuitBreakerMiddleware($factory);
        $request = $this->createRequest();
        $failingHandler = $this->createMock(RpcRequestHandlerInterface::class);
        $failingHandler->method('handle')->willThrowException(new \RuntimeException('boom'));

        // 前 4 次（最少调用数门槛内）抛出业务异常
        for ($i = 0; $i < 4; ++$i) {
            try {
                $middleware->process($request, $failingHandler);
                $this->fail('第 '.($i + 1).' 次调用应抛出业务异常');
            } catch (CallNotPermittedException) {
                $this->fail('第 '.($i + 1).' 次调用尚未达到熔断条件，不应被拒绝');
            } catch (\RuntimeException) {
                // 业务异常，符合预期
            }
        }

        // 失败率达到阈值，第 5 次调用被熔断拒绝
        $this->expectException(CallNotPermittedException::class);
        $middleware->process($request, $failingHandler);
    }
}
