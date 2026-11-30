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

namespace kuiper\db\tests;

use kuiper\db\Criteria;
use kuiper\db\criteria\ExpressionClause;
use kuiper\db\criteria\Sort;
use kuiper\db\StatementInterface;
use PHPUnit\Framework\TestCase;

/**
 * Criteria 的组合能力：AND/OR/NOT 嵌套、IN/NOT IN、matches、alias、filter 与语句构建.
 */
class CriteriaCompositionTest extends TestCase
{
    public function testCreateWithConditionsCombinesWithAnd(): void
    {
        $criteria = Criteria::create(['a' => 1, 'b' => 2]);

        $this->assertSame(['(a = ?) AND (b = ?)', 1, 2], $criteria->getQuery());
    }

    public function testNestedAndOrKeepsParentheses(): void
    {
        $criteria = Criteria::create()
            ->where('a', 1)
            ->and(Criteria::create()->where('b', 2)->or(Criteria::create()->where('c', 3)));

        $this->assertSame(['(a = ?) AND ((b = ?) OR (c = ?))', 1, 2, 3], $criteria->getQuery());
    }

    public function testNotWrapsWholeCondition(): void
    {
        $criteria = Criteria::create()
            ->not(Criteria::create()->where('a', 1)->and(Criteria::create()->where('b', 2)));

        $this->assertSame(['!((a = ?) AND (b = ?))', 1, 2], $criteria->getQuery());
    }

    public function testNotKeepsAllBindValuesOfNestedOrClause(): void
    {
        $criteria = Criteria::create()
            ->not(Criteria::create()->where('a', 1)->or(Criteria::create()->where('b', 2)->or(Criteria::create()->where('c', 3))));

        $this->assertSame(['!((a = ?) OR ((b = ?) OR (c = ?)))', 1, 2, 3], $criteria->getQuery());
    }

    public function testNotOfConditionWithoutBindValuesProducesNoExtraBindValue(): void
    {
        $criteria = Criteria::create()
            ->not(Criteria::create()->expression('NOW() > NOW()'));

        $this->assertSame(['!(NOW() > NOW())'], $criteria->getQuery());
    }

    public function testNotOfEmptyCriteriaKeepsQueryUnchanged(): void
    {
        $criteria = Criteria::create()->where('a', 1)->not(Criteria::create());

        $this->assertSame(['a = ?', 1], $criteria->getQuery());
    }

    public function testOrWithEmptyCriteriaKeepsQueryUnchanged(): void
    {
        $criteria = Criteria::create()->where('a', 1)->or(Criteria::create());

        $this->assertSame(['a = ?', 1], $criteria->getQuery());
    }

    public function testNotInBuildsPlaceholderList(): void
    {
        $criteria = Criteria::create()->notIn('id', [1, 2]);

        $this->assertSame(['id NOT IN (?,?)', 1, 2], $criteria->getQuery());
    }

    public function testEmptyInIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('value expected not empty');

        Criteria::create()->in('id', []);
    }

    public function testEmptyNotInIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('value expected not empty');

        Criteria::create()->notIn('id', []);
    }

    public function testArrayValueWithNonInOperatorIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('> does not support array value');

        Criteria::create()->where('a', [1, 2], '>')->getQuery();
    }

    public function testLimitMustBePositive(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('limit should greater then 0, got 0');

        Criteria::create()->limit(0);
    }

    public function testOffsetIsIndependentOfLimit(): void
    {
        $criteria = Criteria::create()->offset(30);

        $this->assertSame(30, $criteria->getOffset());
        $this->assertNull($criteria->getLimit());
    }

    public function testOnlyEqualOperatorProducesBindValues(): void
    {
        $criteria = Criteria::create()->where('a', 1)->like('b', 'x%');

        $this->assertSame(['a' => 1], $criteria->getBindValues());
    }

    public function testMatchesWithSingleColumnProducesInClause(): void
    {
        $criteria = Criteria::create()->matches([['a' => 1], ['a' => 2]], ['a']);

        $this->assertSame(['a IN (?,?)', 1, 2], $criteria->getQuery());
    }

    public function testMatchesWithMultipleColumnsCombinesConditions(): void
    {
        $criteria = Criteria::create()->matches([['a' => 1, 'b' => 2], ['a' => 1, 'b' => 3]], ['a', 'b']);

        $this->assertSame(['(a = ?) AND (b IN (?,?))', 1, 2, 3], $criteria->getQuery());
    }

    public function testMatchesWithMissingColumnIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('b is required');

        Criteria::create()->matches([['a' => 1]], ['a', 'b']);
    }

    public function testMatchesWithEmptyInputIsNoOp(): void
    {
        $criteria = Criteria::create()->matches([], ['a']);

        $this->assertSame(['1=1'], $criteria->getQuery());
    }

    public function testAliasRenamesColumnsGroupByOrderByAndBindValues(): void
    {
        $criteria = Criteria::create()
            ->select('id', 'name')
            ->where('id', 1)
            ->orderBy([Sort::descend('id')])
            ->groupBy(['name']);

        $aliased = $criteria->alias(['id' => 'u_id', 'name' => 'u_name']);

        $this->assertSame(['u_id', 'u_name'], $aliased->getColumns());
        $this->assertSame(['u_id' => 1], $aliased->getBindValues());
        $this->assertSame(['u_name'], $aliased->getGroupBy());
        $this->assertSame('u_id DESC', (string) $aliased->getOrderBy()[0]);
    }

    public function testAliasKeepsOriginalCriteriaUnchanged(): void
    {
        $criteria = Criteria::create()->select('id')->where('id', 1);

        $criteria->alias(['id' => 'u_id']);

        $this->assertSame(['id'], $criteria->getColumns());
        $this->assertSame(['id' => 1], $criteria->getBindValues());
    }

    public function testFilterWithCallableReplacesExpressionClause(): void
    {
        $criteria = Criteria::create()->where('a', 1)->filter(static function (ExpressionClause $clause): ExpressionClause {
            return new ExpressionClause('x', '=', $clause->getValue());
        });

        $this->assertSame(['x = ?', 1], $criteria->getQuery());
    }

    public function testFilterWithInvalidCallbackReturnIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid filter callback return value');

        Criteria::create()->where('a', 1)->filter(static fn (ExpressionClause $clause) => 'not a clause');
    }

    public function testFilterKeepsRawClauseUntouched(): void
    {
        $criteria = Criteria::create()->expression('NOW() > ?', 1)->filter(static fn (ExpressionClause $clause): ExpressionClause => $clause);

        $this->assertSame(['NOW() > ?', 1], $criteria->getQuery());
    }

    public function testBuildStatementAppliesEveryPart(): void
    {
        $statement = $this->createMock(StatementInterface::class);
        $statement->expects($this->once())->method('where')->with('a = ?', 1)->willReturnSelf();
        $statement->expects($this->once())->method('select')->with('id')->willReturnSelf();
        $statement->expects($this->once())->method('limit')->with(10)->willReturnSelf();
        $statement->expects($this->once())->method('offset')->with(5)->willReturnSelf();
        $statement->expects($this->once())->method('orderBy')->with(['id DESC'])->willReturnSelf();
        $statement->expects($this->once())->method('groupBy')->with(['g'])->willReturnSelf();

        $criteria = Criteria::create()
            ->select('id')
            ->where('a', 1)
            ->limit(10, 5)
            ->orderBy([Sort::descend('id')])
            ->groupBy(['g']);

        $this->assertSame($statement, $criteria->buildStatement($statement));
    }
}
