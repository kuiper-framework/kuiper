<?php

declare(strict_types=1);

namespace kuiper\resilience\core;

use PHPUnit\Framework\TestCase;
use Swoole\Table;

class SwooleTableCounterTest extends TestCase
{
    private ?Table $table = null;

    protected function setUp(): void
    {
        if (!class_exists(Table::class)) {
            $this->markTestSkipped('ext-swoole is not installed');
        }
        $table = new Table(16);
        $table->column(SwooleTableCounter::COLUMN, Table::TYPE_INT);
        $table->create();
        $this->table = $table;
    }

    private function createCounter(int $initial): SwooleTableCounter
    {
        \assert(null !== $this->table);
        $this->table->set('k', [SwooleTableCounter::COLUMN => $initial]);

        return new SwooleTableCounter($this->table, 'k');
    }

    public function testTryConsumeDecrementsWhenEnough(): void
    {
        $counter = $this->createCounter(2);

        $this->assertTrue($counter->tryConsume(2));
        $this->assertSame(0, $counter->get());
        $this->assertFalse($counter->tryConsume());
        $this->assertSame(0, $counter->get());
    }

    public function testTryConsumeRestoresOnUnderflow(): void
    {
        $counter = $this->createCounter(1);

        $this->assertFalse($counter->tryConsume(2));
        $this->assertSame(1, $counter->get());
    }
}
