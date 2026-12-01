<?php

declare(strict_types=1);

namespace kuiper\resilience\core;

use PHPUnit\Framework\TestCase;

class OutcomeTest extends TestCase
{
    public function testSlowAndErrorClassification(): void
    {
        $this->assertFalse(Outcome::SUCCESS->isSlowCall());
        $this->assertFalse(Outcome::SUCCESS->isError());

        $this->assertFalse(Outcome::ERROR->isSlowCall());
        $this->assertTrue(Outcome::ERROR->isError());

        $this->assertTrue(Outcome::SLOW_SUCCESS->isSlowCall());
        $this->assertFalse(Outcome::SLOW_SUCCESS->isError());

        $this->assertTrue(Outcome::SLOW_ERROR->isSlowCall());
        $this->assertTrue(Outcome::SLOW_ERROR->isError());
    }

    public function testAggregationAndEphemeralMeasureUseSameOutcomeMapping(): void
    {
        $counterFactory = new SimpleCounterFactory();
        $aggregation = new Measurement(new CounterSet(
            $counterFactory->create('duration'),
            $counterFactory->create('slow'),
            $counterFactory->create('slow_failed'),
            $counterFactory->create('failed'),
            $counterFactory->create('calls')
        ));
        $outcomes = [Outcome::SUCCESS, Outcome::ERROR, Outcome::SLOW_SUCCESS, Outcome::SLOW_ERROR, Outcome::SLOW_ERROR];

        $ephemeral = new EphemeralMeasure();
        foreach ($outcomes as $outcome) {
            $aggregation->record(10, $outcome);
            $ephemeral->record(10, $outcome);
        }

        // 两个窗口实现必须给出完全一致的统计口径
        $this->assertSame($ephemeral->getTotalDuration(), $aggregation->getTotalDuration());
        $this->assertSame($ephemeral->getTotalNumberOfCalls(), $aggregation->getTotalNumberOfCalls());
        $this->assertSame($ephemeral->getTotalNumberOfSlowCalls(), $aggregation->getTotalNumberOfSlowCalls());
        $this->assertSame($ephemeral->getTotalNumberOfFailedCalls(), $aggregation->getTotalNumberOfFailedCalls());
        $this->assertSame($ephemeral->getTotalNumberOfSlowFailedCalls(), $aggregation->getTotalNumberOfSlowFailedCalls());
    }
}
