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

namespace kuiper\db\tests\criteria;

use kuiper\db\criteria\RawClause;
use PHPUnit\Framework\TestCase;

/**
 * raw SQL 逃生舱：占位符数量必须与绑定值一致，错位绑定到执行期才暴露.
 */
class RawClauseTest extends TestCase
{
    public function testPlaceholderCountMustMatchBindValues(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('expects 2 bind values');

        new RawClause('price > ? AND status = ?', [10]);
    }

    public function testMatchingPlaceholderCountIsAccepted(): void
    {
        $clause = new RawClause('price > ? AND status = ?', [10, 1]);

        $this->assertSame('price > ? AND status = ?', $clause->getExpression());
    }

    /**
     * 字面量里的 ? 不是占位符：LIKE 模式 '%?%' 此前被 substr_count 误判，
     * 合法表达式在构造期即抛（实测）.
     */
    public function testQuestionMarkInsideStringLiteralIsNotAPlaceholder(): void
    {
        $clause = new RawClause("name LIKE '%?%'", []);

        $this->assertSame("name LIKE '%?%'", $clause->getExpression());
        $this->assertSame([], $clause->getBindValues());
    }

    /**
     * 字面量里的 ? 与真实占位符混合时，只统计真实占位符.
     */
    public function testPlaceholderCountIgnoresLiteralsButCountsRealOnes(): void
    {
        $clause = new RawClause("name LIKE '%?%' AND status = ?", ['ok']);

        $this->assertSame(['ok'], $clause->getBindValues());
    }

    /**
     * 双引号字面量与转义引号同样不计入占位符.
     */
    public function testDoubleQuotedAndEscapedLiteralsAreNotPlaceholders(): void
    {
        $clause = new RawClause('note = "a?b" AND label = \'it\'\'s ?\'', []);

        $this->assertSame([], $clause->getBindValues());
    }

    /**
     * 字面量里的 ? 仍然不能替代真实占位符：数量不匹配依旧报错.
     */
    public function testMissingRealPlaceholderIsStillRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('expects 0 bind values');

        new RawClause("name LIKE '%?%'", ['ok']);
    }
}
