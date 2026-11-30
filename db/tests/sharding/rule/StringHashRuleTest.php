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
        $rule = new StringHashRule('name', 4, 'this_function_does_not_exist');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('hashFunction is not callable');

        $rule->getPartition(['name' => 'abc']);
    }
}
