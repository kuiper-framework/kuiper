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
}
