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
        $this->expectExceptionMessage("Invalid date 'int'");

        $rule->getPartition(['created_at' => 20240315]);
    }

    public function testUnparsableDateIsRejected(): void
    {
        $rule = new MonthlyRule('created_at');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid date 'not-a-date'");

        $rule->getPartition(['created_at' => 'not-a-date']);
    }
}
