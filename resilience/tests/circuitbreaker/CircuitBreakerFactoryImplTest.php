<?php

declare(strict_types=1);

namespace kuiper\resilience\tests\circuitbreaker;

use kuiper\event\NullEventDispatcher;
use kuiper\helper\Config;
use kuiper\resilience\circuitbreaker\CircuitBreakerFactoryImpl;
use kuiper\resilience\circuitbreaker\CircuitBreakerImpl;
use kuiper\resilience\circuitbreaker\InMemoryStateStore;
use kuiper\resilience\core\MetricsFactoryImpl;
use kuiper\resilience\core\MockClock;
use kuiper\resilience\core\SimpleCounterFactory;
use PHPUnit\Framework\TestCase;

class CircuitBreakerFactoryImplTest extends TestCase
{
    /**
     * @param array<string, mixed> $options
     */
    private function createFactory(array $options): CircuitBreakerFactoryImpl
    {
        return new CircuitBreakerFactoryImpl(
            new InMemoryStateStore(new MockClock()),
            new SimpleCounterFactory(),
            new MetricsFactoryImpl(new MockClock(), new SimpleCounterFactory()),
            new NullEventDispatcher(),
            Config::create(['application' => ['resilience' => ['circuitbreaker' => $options]]])
        );
    }

    public function testKnownOptionsAreApplied(): void
    {
        $factory = $this->createFactory(['default' => [
            'failure_rate_threshold' => 30,
            'sliding_window_size' => 20,
            'minimum_number_of_calls' => 5,
        ]]);

        $breaker = $factory->create('demo');
        $this->assertInstanceOf(CircuitBreakerImpl::class, $breaker);
        /** @var CircuitBreakerImpl $breaker */
        $config = $breaker->getConfig();

        $this->assertSame(30.0, $config->getFailureRateThreshold());
        $this->assertSame(20, $config->getSlidingWindowSize());
        $this->assertSame(5, $config->getMinimumNumberOfCalls());
    }

    public function testUnknownOptionThrows(): void
    {
        $factory = $this->createFactory(['default' => ['failure_rate_treshold' => 30]]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('failure_rate_treshold');
        $factory->create('demo');
    }

    public function testNonNumericOptionThrows(): void
    {
        $factory = $this->createFactory(['default' => ['sliding_window_size' => 'abc']]);

        $this->expectException(\InvalidArgumentException::class);
        $factory->create('demo');
    }

    public function testUnknownWindowTypeThrows(): void
    {
        $factory = $this->createFactory(['default' => ['sliding_window_type' => 'UNKNOWN']]);

        $this->expectException(\InvalidArgumentException::class);
        $factory->create('demo');
    }

    public function testInjectedClockIsUsed(): void
    {
        $clock = new MockClock();
        $factory = new CircuitBreakerFactoryImpl(
            new InMemoryStateStore($clock),
            new SimpleCounterFactory(),
            new MetricsFactoryImpl($clock, new SimpleCounterFactory()),
            new NullEventDispatcher(),
            null,
            $clock
        );

        $breaker = $factory->create('demo');
        $this->assertInstanceOf(CircuitBreakerImpl::class, $breaker);
        /** @var CircuitBreakerImpl $breaker */
        $this->assertSame($clock, $breaker->getClock());
    }
}
