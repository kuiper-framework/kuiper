<?php

declare(strict_types=1);

namespace kuiper\resilience\tests\circuitbreaker;

use kuiper\resilience\circuitbreaker\CircuitBreakerConfig;
use PHPUnit\Framework\TestCase;

class CircuitBreakerConfigBuilderTest extends TestCase
{
    public function testDefaultsBuild(): void
    {
        $config = CircuitBreakerConfig::builder()->build();

        $this->assertGreaterThanOrEqual(1, $config->getSlidingWindowSize());
        $this->assertGreaterThanOrEqual(1, $config->getMinimumNumberOfCalls());
        $this->assertGreaterThanOrEqual(1, $config->getPermittedNumberOfCallsInHalfOpenState());
    }

    public function testRejectsZeroSlidingWindowSize(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('sliding_window_size');

        CircuitBreakerConfig::builder()->setSlidingWindowSize(0)->build();
    }

    public function testRejectsZeroMinimumNumberOfCalls(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('minimum_number_of_calls');

        CircuitBreakerConfig::builder()->setMinimumNumberOfCalls(0)->build();
    }

    public function testRejectsZeroPermittedCallsInHalfOpenState(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('permitted_number_of_calls_in_half_open_state');

        CircuitBreakerConfig::builder()->setPermittedNumberOfCallsInHalfOpenState(0)->build();
    }
}
