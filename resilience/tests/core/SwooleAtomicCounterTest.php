<?php

declare(strict_types=1);

namespace kuiper\resilience\core;

use PHPUnit\Framework\TestCase;

class SwooleAtomicCounterTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(\Swoole\Atomic::class)) {
            $this->markTestSkipped('ext-swoole is not installed');
        }
    }

    public function testTryConsumeDecrementsWhenEnough(): void
    {
        $counter = new SwooleAtomicCounter();
        $counter->set(2);

        $this->assertTrue($counter->tryConsume(2));
        $this->assertSame(0, $counter->get());
        $this->assertFalse($counter->tryConsume());
        $this->assertSame(0, $counter->get());
    }

    public function testTryConsumeDoesNotGoNegative(): void
    {
        $counter = new SwooleAtomicCounter();
        $counter->set(1);

        $this->assertFalse($counter->tryConsume(2));
        $this->assertSame(1, $counter->get());
    }
}
