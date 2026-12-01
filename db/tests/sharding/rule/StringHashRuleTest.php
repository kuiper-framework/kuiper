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

use kuiper\db\sharding\rule\StringHashRule;
use PHPUnit\Framework\TestCase;

/**
 * 字符串哈希分片：先对字符串取哈希，再按桶数取模.
 */
class StringHashRuleTest extends TestCase
{
    public function testPartitionIsHashModuloBucket(): void
    {
        $rule = new StringHashRule('name', 4);

        $this->assertSame(crc32('a') % 4, $rule->getPartition(['name' => 'a']));
    }

    public function testCustomHashFunctionIsUsed(): void
    {
        $rule = new StringHashRule('name', 4, static fn (string $value): int => strlen($value));

        $this->assertSame(3, $rule->getPartition(['name' => 'abc']));
    }

    public function testNonStringValueIsRejected(): void
    {
        $rule = new StringHashRule('name', 4);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Value of column 'name' must be a string, Got int");

        $rule->getPartition(['name' => 1]);
    }

    public function testNonCallableHashFunctionIsRejected(): void
    {
        // 原断言固化了「非法 callable 首次分区计算才暴露」：校验在热路径上
        // 重复执行且非法配置要等到查询期才报错，现改为构造期一次性校验
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('hashFunction is not callable');

        new StringHashRule('name', 4, 'this_function_does_not_exist');
    }
}
