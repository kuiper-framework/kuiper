<?php

declare(strict_types=1);

namespace kuiper\resilience\tests\circuitbreaker;

use kuiper\resilience\circuitbreaker\CircuitBreakerConfig;
use kuiper\resilience\circuitbreaker\CircuitBreakerImpl;
use kuiper\resilience\circuitbreaker\exception\CallNotPermittedException;
use kuiper\resilience\circuitbreaker\InMemoryStateStore;
use kuiper\resilience\circuitbreaker\State;
use kuiper\resilience\core\MetricsFactoryImpl;
use kuiper\resilience\core\MockClock;
use kuiper\resilience\core\SimpleCounterFactory;
use PHPUnit\Framework\TestCase;

class CircuitBreakerImplTest extends TestCase
{
    private MockClock $clock;

    private SimpleCounterFactory $counterFactory;

    private CircuitBreakerImpl $circuitBreaker;

    protected function setUp(): void
    {
        $this->clock = new MockClock();
        $this->counterFactory = new SimpleCounterFactory();
        $this->circuitBreaker = new CircuitBreakerImpl(
            'breaker.svc',
            CircuitBreakerConfig::builder()
                ->setSlidingWindowSize(4)
                ->setMinimumNumberOfCalls(4)
                ->setFailureRateThreshold(50)
                ->setPermittedNumberOfCallsInHalfOpenState(2)
                ->setWaitIntervalInOpenState(1000)
                ->setIgnoreExceptions([\InvalidArgumentException::class])
                ->build(),
            $this->clock,
            new InMemoryStateStore($this->clock),
            $this->counterFactory,
            new MetricsFactoryImpl($this->clock, $this->counterFactory)
        );
    }

    public function testOpensAfterConsecutiveFailures(): void
    {
        for ($i = 0; $i < 4; ++$i) {
            try {
                $this->circuitBreaker->call(static fn () => throw new \RuntimeException('boom'));
                $this->fail('call should rethrow the exception');
            } catch (\RuntimeException) {
                // expected
            }
        }

        $this->assertSame(State::OPEN, $this->circuitBreaker->getState());
    }

    public function testDoesNotOpenBelowMinimumCalls(): void
    {
        for ($i = 0; $i < 3; ++$i) {
            try {
                $this->circuitBreaker->call(static fn () => throw new \RuntimeException('boom'));
            } catch (\RuntimeException) {
                // expected
            }
        }

        $this->assertSame(State::CLOSED, $this->circuitBreaker->getState());
    }

    public function testHalfOpenProbeRecoversToClosed(): void
    {
        $this->openCircuit();
        $this->clock->tick(1001);

        // 半开配额 2，两次探测成功：minimum 被 cap 到窗口 2，达到即回 CLOSED
        $result = $this->circuitBreaker->call(static fn (): string => 'ok');
        $this->assertSame('ok', $result);
        $this->assertSame(State::HALF_OPEN, $this->circuitBreaker->getState());

        $this->circuitBreaker->call(static fn (): string => 'ok');
        $this->assertSame(State::CLOSED, $this->circuitBreaker->getState());
    }

    public function testHalfOpenProbeFailureReopens(): void
    {
        $this->openCircuit();
        $this->clock->tick(1001);

        try {
            $this->circuitBreaker->call(static fn () => throw new \RuntimeException('boom'));
        } catch (\RuntimeException) {
            // expected
        }
        // 1 次探测失败，样本 1 < 半开门槛 2，保持半开
        $this->assertSame(State::HALF_OPEN, $this->circuitBreaker->getState());

        try {
            $this->circuitBreaker->call(static fn () => throw new \RuntimeException('boom'));
        } catch (\RuntimeException) {
            // expected
        }
        // 2/2 失败，达到失败率阈值，回到 OPEN
        $this->assertSame(State::OPEN, $this->circuitBreaker->getState());
    }

    public function testHalfOpenExhaustedQuotaKeepsHalfOpenState(): void
    {
        $this->openCircuit();
        $this->clock->tick(1001);

        // 探测 1 转入半开
        $this->circuitBreaker->call(static fn (): string => 'ok');
        $this->assertSame(State::HALF_OPEN, $this->circuitBreaker->getState());

        // 模拟配额被并发请求占满
        $this->counterFactory->create('breaker.svc.calls_half_open')->set(0);

        try {
            $this->circuitBreaker->call(static fn (): string => 'ok');
            $this->fail('exhausted quota should reject the call');
        } catch (CallNotPermittedException) {
            // expected
        }

        // 配额耗尽时保持半开，等待探测结果判定，而不是打回 OPEN
        $this->assertSame(State::HALF_OPEN, $this->circuitBreaker->getState());
        // 半开的拒绝计入独立计数器，不混入主指标（与 getNumberOfNotPermittedCalls
        // 的契约一致：主指标只统计 OPEN / FORCED_OPEN 的拒绝）
        $this->assertSame(0, $this->circuitBreaker->getMetrics()->getNumberOfNotPermittedCalls());
        $this->assertSame(1, $this->counterFactory->create('breaker.svc.not_permitted_calls.half_open')->get());
    }

    public function testIgnoredExceptionDoesNotCountAsFailure(): void
    {
        try {
            $this->circuitBreaker->call(static fn () => throw new \InvalidArgumentException('bad request'));
            $this->fail('ignored exception should be rethrown');
        } catch (\InvalidArgumentException) {
            // expected: 忽略类异常原样抛出
        }
        try {
            $this->circuitBreaker->call(static fn () => throw new \InvalidArgumentException('bad request'));
        } catch (\InvalidArgumentException) {
            // expected
        }

        $metrics = $this->circuitBreaker->getMetrics();
        $this->assertSame(0, $metrics->getNumberOfFailedCalls());
        $this->assertSame(State::CLOSED, $this->circuitBreaker->getState());
    }

    public function testMockClockDrivesOpenWaitInterval(): void
    {
        $this->openCircuit();

        // 未到等待时长，保持 OPEN 并拒绝调用
        $this->clock->tick(500);
        try {
            $this->circuitBreaker->call(static fn (): string => 'ok');
            $this->fail('open circuit should reject the call');
        } catch (CallNotPermittedException) {
            // expected
        }
        $this->assertSame(State::OPEN, $this->circuitBreaker->getState());
        // OPEN 状态的拒绝计入主指标
        $this->assertSame(1, $this->circuitBreaker->getMetrics()->getNumberOfNotPermittedCalls());

        // MockClock 推进超过等待时长，下一次调用触发 OPEN -> HALF_OPEN
        $this->clock->tick(501);
        $this->circuitBreaker->call(static fn (): string => 'ok');
        $this->assertSame(State::HALF_OPEN, $this->circuitBreaker->getState());
    }

    public function testOpenWaitIntervalUsesPersistedAttempts(): void
    {
        $breaker = new CircuitBreakerImpl(
            'breaker.backoff',
            CircuitBreakerConfig::builder()
                ->setSlidingWindowSize(4)
                ->setMinimumNumberOfCalls(4)
                ->setFailureRateThreshold(50)
                ->setPermittedNumberOfCallsInHalfOpenState(2)
                // 递增退避：第 N 次尝试等待 N * 1000ms
                ->setWaitIntervalFunctionInOpenState(static fn (int $attempts): int => $attempts * 1000)
                ->build(),
            $this->clock,
            new InMemoryStateStore($this->clock),
            $this->counterFactory,
            new MetricsFactoryImpl($this->clock, $this->counterFactory)
        );

        // 第一次 OPEN：attempts=1，等待 1000ms
        $this->openBreakerAfterFailures($breaker);
        $this->assertSame(State::OPEN, $breaker->getState());

        // 等待到期进入 HALF_OPEN，探测 1/2 成功，保持半开
        $this->clock->tick(1001);
        $breaker->call(static fn (): string => 'ok');
        $this->assertSame(State::HALF_OPEN, $breaker->getState());

        // 第二次探测失败，2/2 达到失败率阈值 -> 重新 OPEN，attempts 递增到 3
        try {
            $breaker->call(static fn () => throw new \RuntimeException('boom'));
        } catch (\RuntimeException) {
            // expected
        }
        $this->assertSame(State::OPEN, $breaker->getState());

        // 距第二次 OPEN 只过 1001ms。若 reset() 未恢复持久化的 attempts（仍是 1），
        // 会按 1000ms 等待误判为到期而放行；正确实现应按 attempts=3 等待 3000ms
        $this->clock->tick(1001);
        try {
            $breaker->call(static fn (): string => 'ok');
            $this->fail('short wait should stay open when attempts are persisted');
        } catch (CallNotPermittedException) {
            // expected
        }
        $this->assertSame(State::OPEN, $breaker->getState());

        // 累计满 3000ms 后才进入 HALF_OPEN
        $this->clock->tick(2000);
        $breaker->call(static fn (): string => 'ok');
        $this->assertSame(State::HALF_OPEN, $breaker->getState());
    }

    public function testErrorIsCountedAsFailure(): void
    {
        // 与 RetryImpl 一致：\Error（TypeError 等）也计入熔断失败
        for ($i = 0; $i < 4; ++$i) {
            try {
                $this->circuitBreaker->call(static fn () => throw new \TypeError('boom'));
                $this->fail('call should rethrow the error');
            } catch (\TypeError) {
                // expected
            }
        }

        $this->assertSame(State::OPEN, $this->circuitBreaker->getState());
    }

    public function testGetEventDispatcherIsStable(): void
    {
        // getEventDispatcher 不再惰性写入：未注入时返回构造期设置的空实现
        $this->assertSame($this->circuitBreaker->getEventDispatcher(), $this->circuitBreaker->getEventDispatcher());
    }

    private function openCircuit(): void
    {
        $this->openBreakerAfterFailures($this->circuitBreaker);
    }

    private function openBreakerAfterFailures(CircuitBreakerImpl $breaker): void
    {
        for ($i = 0; $i < 4; ++$i) {
            try {
                $breaker->call(static fn () => throw new \RuntimeException('boom'));
            } catch (\RuntimeException) {
                // expected
            }
        }
        $this->assertSame(State::OPEN, $breaker->getState());
    }
}
