<?php

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace kuiper\task\beanstalk;

use PHPUnit\Framework\TestCase;

class FailRetryTest extends TestCase
{
    public function testBackoffDelayGrowsExponentially(): void
    {
        $failRetry = new FailRetry(base: 15, cap: 3600);

        self::assertSame(15, $failRetry->backoffDelay(0), '首次失败退避 15s');
        self::assertSame(30, $failRetry->backoffDelay(1));
        self::assertSame(60, $failRetry->backoffDelay(2));
        self::assertSame(120, $failRetry->backoffDelay(3));
    }

    public function testBackoffDelayShiftsAtMostEightTimes(): void
    {
        // 位移封顶 8 次（1 × 2⁸ = 256），再往后不再翻倍
        $failRetry = new FailRetry(base: 1, cap: 3600);
        self::assertSame(256, $failRetry->backoffDelay(8));
        self::assertSame(256, $failRetry->backoffDelay(20));
    }

    public function testBackoffDelayCapsAtConfiguredLimit(): void
    {
        // 生产默认 15s 起 1h 封顶：15 × 2⁸ 超过 cap 后截断
        $failRetry = new FailRetry(base: 15, cap: 3600);
        self::assertSame(3600, $failRetry->backoffDelay(9));
        self::assertSame(3600, $failRetry->backoffDelay(20));

        // 小基数场景不触顶
        $fast = new FailRetry(base: 1, cap: 10);
        self::assertSame(8, $fast->backoffDelay(3));
        self::assertSame(10, $fast->backoffDelay(10), '1 × 2¹⁰ > cap 10，截断');
    }

    public function testDefaultsMatchJobQueueProductionValues(): void
    {
        $failRetry = new FailRetry();

        self::assertSame(5, $failRetry->maxRetries, '默认 5 次（与 job-queue maxFailureRetries 同值）');
        self::assertSame(15, $failRetry->base);
        self::assertSame(3600, $failRetry->cap);
    }
}
