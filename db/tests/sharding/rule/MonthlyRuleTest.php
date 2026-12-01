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

namespace kuiper\db\tests\sharding\rule;

use kuiper\db\sharding\rule\MonthlyRule;
use PHPUnit\Framework\TestCase;

/**
 * 按月分片：分片键必须是可解析的日期字符串，分片名为 "ym".
 */
class MonthlyRuleTest extends TestCase
{
    public function testPartitionIsYearAndMonth(): void
    {
        $rule = new MonthlyRule('created_at');

        $this->assertSame('2403', $rule->getPartition(['created_at' => '2024-03-15 10:00:00']));
    }

    public function testPartitionChangesWithMonth(): void
    {
        $rule = new MonthlyRule('created_at');

        $this->assertSame('2411', $rule->getPartition(['created_at' => '2024-11-01']));
    }

    public function testNonStringValueIsRejected(): void
    {
        $rule = new MonthlyRule('created_at');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must be a date string, got int');

        $rule->getPartition(['created_at' => 20240315]);
    }

    public function testTimezoneIsFixedAndIndependentOfGlobalDefault(): void
    {
        // 原实现走 date_default_timezone_get()：同一日期在不同节点可能落
        // 不同分片表（例如 UTC 与 Asia/Shanghai 的月初）
        $defaultTimezone = date_default_timezone_get();
        date_default_timezone_set('Asia/Shanghai');
        try {
            $rule = new MonthlyRule('created_at');
            $utcRule = new MonthlyRule('created_at', new \DateTimeZone('UTC'));
            $shanghaiRule = new MonthlyRule('created_at', new \DateTimeZone('Asia/Shanghai'));

            // 带时区字符串：2024-02-29T20:00Z 在 UTC 是 2 月，在 Asia/Shanghai 是 3 月
            $this->assertSame('2402', $utcRule->getPartition(['created_at' => '2024-02-29T20:00:00Z']));
            $this->assertSame('2403', $shanghaiRule->getPartition(['created_at' => '2024-02-29T20:00:00Z']));
            // 默认 UTC，与全局 date_default_timezone_set 无关
            $this->assertSame('2402', $rule->getPartition(['created_at' => '2024-02-29T20:00:00Z']));
            // 无时区字符串按注入时区解释，字面月份不变
            $this->assertSame('2402', $rule->getPartition(['created_at' => '2024-02-29 20:00:00']));
            $this->assertSame('2402', $shanghaiRule->getPartition(['created_at' => '2024-02-29 20:00:00']));
        } finally {
            date_default_timezone_set($defaultTimezone);
        }
    }

    public function testUnparsableDateIsRejected(): void
    {
        $rule = new MonthlyRule('created_at');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid date 'not-a-date'");

        $rule->getPartition(['created_at' => 'not-a-date']);
    }
}
