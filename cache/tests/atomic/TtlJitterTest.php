<?php

declare(strict_types=1);

namespace kuiper\cache\tests\atomic;

use kuiper\cache\atomic\TtlJitter;
use PHPUnit\Framework\TestCase;

final class TtlJitterTest extends TestCase
{
    public function testApplyStaysWithinRatioBounds(): void
    {
        for ($i = 0; $i < 200; ++$i) {
            $ttl = TtlJitter::apply(3600, 0.1);
            $this->assertGreaterThanOrEqual(3600 - 360, $ttl, 'jitter 下界');
            $this->assertLessThanOrEqual(3600 + 360, $ttl, 'jitter 上界');
        }
    }

    public function testApplyProducesVaryingValues(): void
    {
        $values = [];
        for ($i = 0; $i < 50; ++$i) {
            $values[TtlJitter::apply(1000, 0.2)] = true;
        }
        $this->assertGreaterThan(1, \count($values), '多次 apply 应产生不同值（抖动生效）');
    }

    public function testZeroRatioDisablesJitter(): void
    {
        $this->assertSame(300, TtlJitter::apply(300, 0));
    }

    public function testNonPositiveTtlIsReturnedAsIs(): void
    {
        $this->assertSame(0, TtlJitter::apply(0));
        $this->assertSame(-5, TtlJitter::apply(-5, 0.1));
    }

    public function testSmallTtlStillJittersByAtLeastOneSecond(): void
    {
        // ttl=5、ratio=0.1 → spread = max(1, round(0.5)) = 1 → [4, 6]
        for ($i = 0; $i < 50; ++$i) {
            $ttl = TtlJitter::apply(5, 0.1);
            $this->assertGreaterThanOrEqual(4, $ttl);
            $this->assertLessThanOrEqual(6, $ttl);
        }
    }
}
