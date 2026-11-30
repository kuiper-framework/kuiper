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

use kuiper\db\Criteria;
use kuiper\db\criteria\ExpressionClause;
use PHPUnit\Framework\TestCase;

/**
 * 表达式子句：记录列名、操作符与值，并提供操作符分类判断.
 */
class ExpressionClauseTest extends TestCase
{
    public function testAccessorsReturnConstructorArguments(): void
    {
        $clause = new ExpressionClause('status', '=', 1);

        $this->assertSame('status', $clause->getColumn());
        $this->assertSame('=', $clause->getOperator());
        $this->assertSame(1, $clause->getValue());
    }

    public function testInOperatorIsInClause(): void
    {
        $clause = new ExpressionClause('id', Criteria::OPERATOR_IN, [1, 2]);

        $this->assertTrue($clause->isInClause());
        $this->assertFalse($clause->isLikeClause());
        $this->assertFalse($clause->isEqualClause());
    }

    public function testNotInOperatorIsInClause(): void
    {
        $clause = new ExpressionClause('id', Criteria::OPERATOR_NOT_IN, [1, 2]);

        $this->assertTrue($clause->isInClause());
    }

    public function testLikeOperatorIsLikeClause(): void
    {
        $clause = new ExpressionClause('name', Criteria::OPERATOR_LIKE, 'a%');

        $this->assertTrue($clause->isLikeClause());
        $this->assertFalse($clause->isInClause());
        $this->assertFalse($clause->isEqualClause());
    }

    public function testNotLikeOperatorIsLikeClauseIgnoringCase(): void
    {
        $clause = new ExpressionClause('name', 'not like', 'a%');

        $this->assertTrue($clause->isLikeClause());
    }

    public function testEqualOperatorIsEqualClause(): void
    {
        $clause = new ExpressionClause('status', Criteria::OPERATOR_EQUAL, 1);

        $this->assertTrue($clause->isEqualClause());
        $this->assertFalse($clause->isInClause());
        $this->assertFalse($clause->isLikeClause());
    }
}
