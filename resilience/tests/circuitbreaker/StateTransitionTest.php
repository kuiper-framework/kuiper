<?php

declare(strict_types=1);

namespace kuiper\resilience\tests\circuitbreaker;

use kuiper\resilience\circuitbreaker\CircuitBreakerConfig;
use kuiper\resilience\circuitbreaker\CircuitBreakerImpl;
use kuiper\resilience\circuitbreaker\exception\IllegalStateTransitionException;
use kuiper\resilience\circuitbreaker\InMemoryStateStore;
use kuiper\resilience\circuitbreaker\State;
use kuiper\resilience\core\MetricsFactoryImpl;
use kuiper\resilience\core\MockClock;
use kuiper\resilience\core\SimpleCounterFactory;
use PHPUnit\Framework\TestCase;

class StateTransitionTest extends TestCase
{
    private function createCircuitBreaker(): CircuitBreakerImpl
    {
        $clock = new MockClock();

        return new CircuitBreakerImpl(
            'transition.svc',
            CircuitBreakerConfig::builder()->build(),
            $clock,
            new InMemoryStateStore($clock),
            new SimpleCounterFactory(),
            new MetricsFactoryImpl($clock, new SimpleCounterFactory())
        );
    }

    public function testTransitionToForcedOpenFromClosed(): void
    {
        $cb = $this->createCircuitBreaker();

        $cb->transitionToForcedOpenState();

        $this->assertSame(State::FORCED_OPEN, $cb->getState());
    }

    public function testTransitionToDisabledFromClosed(): void
    {
        $cb = $this->createCircuitBreaker();

        $cb->transitionToDisabledState();

        $this->assertSame(State::DISABLED, $cb->getState());
    }

    public function testTransitionToForcedOpenFromOpen(): void
    {
        $cb = $this->createCircuitBreaker();
        $cb->transitionToOpenState();

        $cb->transitionToForcedOpenState();

        $this->assertSame(State::FORCED_OPEN, $cb->getState());
    }

    public function testTransitionToCloseFromForcedOpen(): void
    {
        $cb = $this->createCircuitBreaker();
        $cb->transitionToForcedOpenState();

        $cb->transitionToCloseState();

        $this->assertSame(State::CLOSED, $cb->getState());
    }

    public function testTransitionToDisabledFromForcedOpen(): void
    {
        $cb = $this->createCircuitBreaker();
        $cb->transitionToForcedOpenState();

        $cb->transitionToDisabledState();

        $this->assertSame(State::DISABLED, $cb->getState());
    }

    public function testIllegalTransitionFromClosedToHalfOpen(): void
    {
        $cb = $this->createCircuitBreaker();

        $this->expectException(IllegalStateTransitionException::class);
        $cb->transitionToHalfOpen();
    }

    public function testIllegalTransitionFromClosedToClosed(): void
    {
        $cb = $this->createCircuitBreaker();

        $this->expectException(IllegalStateTransitionException::class);
        $cb->transitionToCloseState();
    }
}
