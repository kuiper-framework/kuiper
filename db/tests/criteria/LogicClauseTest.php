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

use kuiper\db\criteria\AndClause;
use kuiper\db\criteria\ExpressionClause;
use kuiper\db\criteria\LogicClause;
use kuiper\db\criteria\NotClause;
use kuiper\db\criteria\OrClause;
use kuiper\db\criteria\RawClause;
use PHPUnit\Framework\TestCase;

/**
 * 逻辑组合子句：And/Or 保存左右两侧，Not 包裹一个子句，Raw 保存原始 SQL 与绑定值.
 */
class LogicClauseTest extends TestCase
{
    public function testAndClauseKeepsLeftAndRight(): void
    {
        $left = new ExpressionClause('a', '=', 1);
        $right = new ExpressionClause('b', '=', 2);

        $clause = new AndClause($left, $right);

        $this->assertSame($left, $clause->getLeft());
        $this->assertSame($right, $clause->getRight());
    }

    public function testOrClauseKeepsLeftAndRight(): void
    {
        $left = new ExpressionClause('a', '=', 1);
        $right = new ExpressionClause('b', '=', 2);

        $clause = new OrClause($left, $right);

        $this->assertSame($left, $clause->getLeft());
        $this->assertSame($right, $clause->getRight());
    }

    public function testAndAndOrClausesAreLogicClauses(): void
    {
        $this->assertInstanceOf(LogicClause::class, new AndClause(
            new ExpressionClause('a', '=', 1),
            new ExpressionClause('b', '=', 2)
        ));
        $this->assertInstanceOf(LogicClause::class, new OrClause(
            new ExpressionClause('a', '=', 1),
            new ExpressionClause('b', '=', 2)
        ));
    }

    public function testNotClauseKeepsInnerClause(): void
    {
        $inner = new ExpressionClause('a', '=', 1);

        $this->assertSame($inner, (new NotClause($inner))->getClause());
    }

    public function testRawClauseKeepsExpressionAndBindValues(): void
    {
        $clause = new RawClause('a = ? AND b = ?', [1, 2]);

        $this->assertSame('a = ? AND b = ?', $clause->getExpression());
        $this->assertSame([1, 2], $clause->getBindValues());
    }

    public function testRawClauseAcceptsEmptyBindValues(): void
    {
        $clause = new RawClause('NOW()', []);

        $this->assertSame([], $clause->getBindValues());
    }

    public function testLogicClauseExposesItsOperator(): void
    {
        $left = new ExpressionClause('a', '=', 1);
        $right = new ExpressionClause('b', '=', 2);

        $this->assertSame('AND', (new AndClause($left, $right))->getOperator());
        $this->assertSame('OR', (new OrClause($left, $right))->getOperator());
    }
}
