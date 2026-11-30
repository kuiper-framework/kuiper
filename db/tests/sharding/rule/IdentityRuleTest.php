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

use kuiper\db\sharding\rule\IdentityRule;
use PHPUnit\Framework\TestCase;

/**
 * 固定分片规则：忽略分片键，始终返回构造时指定的分片编号.
 */
class IdentityRuleTest extends TestCase
{
    public function testIntPartitionIsAlwaysReturned(): void
    {
        $rule = new IdentityRule(3);

        $this->assertSame(3, $rule->getPartition([]));
        $this->assertSame(3, $rule->getPartition(['user_id' => 99]));
    }

    public function testStringPartitionIsAlwaysReturned(): void
    {
        $rule = new IdentityRule('db1');

        $this->assertSame('db1', $rule->getPartition([]));
        $this->assertSame('db1', $rule->getPartition(['user_id' => 99]));
    }
}
