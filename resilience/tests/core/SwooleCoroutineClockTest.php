<?php

declare(strict_types=1);

namespace kuiper\resilience\core;

use PHPUnit\Framework\TestCase;

class SwooleCoroutineClockTest extends TestCase
{
    private function requireSwooleExtension(): void
    {
        if (!class_exists(\Swoole\Coroutine::class)) {
            $this->markTestSkipped('ext-swoole is not installed');
        }
    }

    public function testTimeIsCurrent(): void
    {
        $this->requireSwooleExtension();
        $clock = new SwooleCoroutineClock();
        $before = (int) (microtime(true) * 1000);
        $now = $clock->getTimeInMillis();

        $this->assertGreaterThanOrEqual($before, $now);
        $this->assertLessThanOrEqual((int) (microtime(true) * 1000), $now);
        $this->assertEqualsWithDelta(time(), $clock->getEpochSecond(), 1);
    }

    public function testSleepOutsideCoroutineFallsBackToBlocking(): void
    {
        $this->requireSwooleExtension();
        $clock = new SwooleCoroutineClock();
        $start = microtime(true);

        $clock->sleep(5);

        // 非协程上下文回退 usleep(5ms)：既不能提前返回，也不该阻塞明显超过 5ms
        $elapsed = (microtime(true) - $start) * 1000;
        $this->assertGreaterThanOrEqual(4, $elapsed);
        $this->assertLessThan(1000, $elapsed);
    }
}
