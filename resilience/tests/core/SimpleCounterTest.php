<?php

declare(strict_types=1);

namespace kuiper\resilience\core;

use PHPUnit\Framework\TestCase;

class SimpleCounterTest extends TestCase
{
    public function testTryConsumeDecrementsWhenEnough(): void
    {
        $counter = new SimpleCounter();
        $counter->set(2);

        $this->assertTrue($counter->tryConsume(2));
        $this->assertSame(0, $counter->get());
        $this->assertFalse($counter->tryConsume());
        $this->assertSame(0, $counter->get());
    }

    public function testTryConsumeDoesNotGoNegative(): void
    {
        $counter = new SimpleCounter();
        $counter->set(1);

        $this->assertFalse($counter->tryConsume(2));
        $this->assertSame(1, $counter->get());
    }
}
