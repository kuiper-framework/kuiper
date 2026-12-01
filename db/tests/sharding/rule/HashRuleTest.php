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

use kuiper\db\sharding\rule\HashRule;
use PHPUnit\Framework\TestCase;

/**
 * 哈希分片：分片键必须是整数，取模得到分片编号.
 */
class HashRuleTest extends TestCase
{
    private HashRule $rule;

    protected function setUp(): void
    {
        $this->rule = new HashRule('user_id', 4);
    }

    public function testFieldAndBucketAreExposed(): void
    {
        $this->assertSame('user_id', $this->rule->getField());
        $this->assertSame(4, $this->rule->getBucket());
    }

    public function testPartitionIsValueModuloBucket(): void
    {
        $this->assertSame(1, $this->rule->getPartition(['user_id' => 5]));
        $this->assertSame(0, $this->rule->getPartition(['user_id' => 4]));
    }

    public function testNumericStringIsAccepted(): void
    {
        $this->assertSame(1, $this->rule->getPartition(['user_id' => '5']));
    }

    public function testNonNumericStringIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Value of column 'user_id' must be an integer, Got string");

        $this->rule->getPartition(['user_id' => 'abc']);
    }

    public function testFractionalNumberIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        // 原 AbstractRule 不校验 field 存在与值类型，由子类报 'must be an integer'；
        // 校验统一上移到 AbstractRule::getPartition 后文案变化
        $this->expectExceptionMessage('Sharding field "user_id" must be int or string, float given');

        $this->rule->getPartition(['user_id' => 1.5]);
    }

    public function testMissingFieldIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Sharding field "user_id" is missing');

        $this->rule->getPartition([]);
    }
}
