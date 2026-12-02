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

namespace kuiper\db;

use kuiper\db\criteria\Sort;
use PHPUnit\Framework\TestCase;

class CriteriaTest extends TestCase
{
    public function testEmptyCriteriaMatchesEverything(): void
    {
        $this->assertSame(['1=1'], Criteria::create()->getQuery());
    }

    public function testEqualsCondition(): void
    {
        $this->assertSame(['id = ?', 10], Criteria::create()->where('id', 10)->getQuery());
    }

    public function testInCondition(): void
    {
        $this->assertSame(
            ['id IN (?,?,?)', 1, 2, 3],
            Criteria::create()->in('id', [1, 2, 3])->getQuery()
        );
    }

    public function testAndCombination(): void
    {
        $criteria = Criteria::create()
            ->where('status', 1)
            ->and(Criteria::create()->where('type', 'A'));

        $this->assertSame(['(status = ?) AND (type = ?)', 1, 'A'], $criteria->getQuery());
    }

    public function testOrCombination(): void
    {
        $criteria = Criteria::create()
            ->where('status', 1)
            ->or(Criteria::create()->where('status', 2));

        $this->assertSame(['(status = ?) OR (status = ?)', 1, 2], $criteria->getQuery());
    }

    public function testOrWhereCombinesWithOr(): void
    {
        $criteria = Criteria::create()
            ->where('status', 1)
            ->orWhere('status', 2);

        $this->assertSame(['(status = ?) OR (status = ?)', 1, 2], $criteria->getQuery());
    }

    public function testNotWrapsCondition(): void
    {
        $criteria = Criteria::create()->not(Criteria::create()->where('deleted', 1));

        $this->assertSame(['!(deleted = ?)', 1], $criteria->getQuery());
    }

    public function testLikeCondition(): void
    {
        $this->assertSame(
            ['name LIKE ?', 'foo%'],
            Criteria::create()->like('name', 'foo%')->getQuery()
        );
    }

    public function testExpressionCondition(): void
    {
        $this->assertSame(
            ['created_at > ?', '2026-01-01'],
            Criteria::create()->expression('created_at > ?', '2026-01-01')->getQuery()
        );
    }

    public function testCombinationMutatesSelfAndReturnsSameInstance(): void
    {
        $base = Criteria::create()->where('status', 1);
        $combined = $base->and(Criteria::create()->where('type', 'A'));

        // and() 原地合并并返回自身（Criteria 是可变对象）
        $this->assertSame($base, $combined);
        $this->assertSame(['(status = ?) AND (type = ?)', 1, 'A'], $base->getQuery());
    }

    public function testLimitAndOffset(): void
    {
        $criteria = Criteria::create()->limit(10, 20);

        $this->assertSame(10, $criteria->getLimit());
        $this->assertSame(20, $criteria->getOffset());
    }

    public function testOrderByAndGroupBy(): void
    {
        $criteria = Criteria::create()
            ->orderBy(['created_at' => 'DESC'])
            ->groupBy(['status']);

        // 键值对形态在 orderBy() 调用时归一化为 Sort 实例，与列表形态存储一致
        $orderBy = $criteria->getOrderBy();
        $this->assertCount(1, $orderBy);
        $this->assertInstanceOf(Sort::class, $orderBy[0]);
        $this->assertSame('created_at DESC', (string) $orderBy[0]);
        $this->assertSame(['status'], $criteria->getGroupBy());
    }

    public function testSelectColumns(): void
    {
        $this->assertSame(['id', 'name'], Criteria::create()->select('id', 'name')->getColumns());
    }
}
