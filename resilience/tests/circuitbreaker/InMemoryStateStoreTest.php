<?php

declare(strict_types=1);

namespace kuiper\resilience\tests\circuitbreaker;

use kuiper\resilience\circuitbreaker\InMemoryStateStore;
use kuiper\resilience\circuitbreaker\State;
use PHPUnit\Framework\TestCase;

/**
 * 进程内熔断状态存储.
 */
class InMemoryStateStoreTest extends TestCase
{
    public function testReturnsClosedStateWhenNotStored(): void
    {
        $store = new InMemoryStateStore();

        $this->assertSame(State::CLOSED, $store->getState('demo'));
        $this->assertSame(0, $store->getOpenAt('demo'));
    }

    public function testStoresAndReadsState(): void
    {
        $store = new InMemoryStateStore();
        $store->setState('demo', State::HALF_OPEN);

        $this->assertSame(State::HALF_OPEN, $store->getState('demo'));
    }

    public function testRecordsOpenAtOnlyInOpenState(): void
    {
        $store = new InMemoryStateStore();

        $store->setState('demo', State::OPEN);
        $this->assertGreaterThan(0, $store->getOpenAt('demo'));

        $store->setState('demo', State::CLOSED);
        $this->assertSame(0, $store->getOpenAt('demo'));
    }

    public function testClearRemovesState(): void
    {
        $store = new InMemoryStateStore();
        $store->setState('demo', State::OPEN);

        $store->clear('demo');

        $this->assertSame(State::CLOSED, $store->getState('demo'));
        $this->assertSame(0, $store->getOpenAt('demo'));
    }

    public function testStoresAndReadsAttempts(): void
    {
        $store = new InMemoryStateStore();
        $this->assertSame(0, $store->getAttempts('demo'));

        $store->setAttempts('demo', 3);
        $this->assertSame(3, $store->getAttempts('demo'));

        $store->clear('demo');
        $this->assertSame(0, $store->getAttempts('demo'));
    }
}
