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

use Aura\SqlQuery\QueryFactory;
use kuiper\db\Connection;
use kuiper\db\Criteria;
use kuiper\db\criteria\Sort;
use kuiper\db\QueryBuilder;
use kuiper\db\SingleConnectionPool;
use kuiper\db\StatementInterface;
use kuiper\event\NullEventDispatcher;
use PHPUnit\Framework\TestCase;

/**
 * Criteria 的真实 SQL 执行路径：orderBy 两种形态与命名绑定值（SQLite 内存库）.
 */
class CriteriaSqliteTest extends TestCase
{
    private SingleConnectionPool $pool;

    private QueryBuilder $builder;

    protected function setUp(): void
    {
        $this->pool = new SingleConnectionPool(new Connection('sqlite::memory:'));
        $this->builder = new QueryBuilder($this->pool, new QueryFactory('sqlite'));
        $this->builder->setEventDispatcher(new NullEventDispatcher());

        $this->pool->take()->getPdo()->exec(
            'CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, dept_id INTEGER, status TEXT DEFAULT \'ACTIVE\')'
        );
        $this->pool->take()->getPdo()->exec(
            "INSERT INTO users (name, dept_id) VALUES ('foo', 1), ('bar', 2), ('baz', 1)"
        );
    }

    private function query(Criteria $criteria): StatementInterface
    {
        $stmt = $this->builder->from('users')->select('id', 'name');
        $criteria->buildStatement($stmt)->query();

        return $stmt;
    }

    public function testOrderByKeyValueArrayExecutes(): void
    {
        $rows = $this->query(Criteria::create()->orderBy(['id' => Sort::DESC]))->fetchAll(\PDO::FETCH_ASSOC);

        $this->assertSame([3, 2, 1], array_column($rows, 'id'));
    }

    public function testOrderByListOfSortInstancesExecutes(): void
    {
        $rows = $this->query(Criteria::create()->orderBy([Sort::descend('id'), Sort::ascend('name')]))->fetchAll(\PDO::FETCH_ASSOC);

        $this->assertSame([3, 2, 1], array_column($rows, 'id'));
    }

    public function testOrderByKeyValueNormalizesToSortInstance(): void
    {
        $criteria = Criteria::create()->orderBy(['id' => Sort::DESC]);

        $orderBy = $criteria->getOrderBy();
        $this->assertCount(1, $orderBy);
        $this->assertInstanceOf(Sort::class, $orderBy[0]);
        $this->assertSame('id DESC', (string) $orderBy[0]);
    }

    public function testOrderByLowercaseDirectionIsNormalized(): void
    {
        $criteria = Criteria::create()->orderBy(['id' => 'desc']);

        $orderBy = $criteria->getOrderBy();
        $this->assertInstanceOf(Sort::class, $orderBy[0]);
        $this->assertSame('id DESC', (string) $orderBy[0]);
    }

    public function testOrderByInvalidDirectionThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid sort direction');

        Criteria::create()->orderBy(['id' => 'sideways']);
    }

    public function testOrderByNonStringDirectionThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid sort direction');

        Criteria::create()->orderBy(['id' => 1]);
    }

    public function testOrderByNonSortListElementStillRejectedAtBuildTime(): void
    {
        $criteria = Criteria::create()->orderBy(['id']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('orderBy expects Sort instances');

        $this->query($criteria);
    }

    public function testNamedBindValuesCoverAllNamedConditions(): void
    {
        $criteria = Criteria::create()
            ->where('status', 'ACTIVE')
            ->in('dept_id', [1, 2]);

        $this->assertSame(['status' => 'ACTIVE', 'dept_id' => [1, 2]], $criteria->getNamedBindValues());
        // 既有 getBindValues() 语义不变：只收录等值条件
        $this->assertSame(['status' => 'ACTIVE'], $criteria->getBindValues());
    }

    public function testNamedBindValuesCoverNestedConditions(): void
    {
        $criteria = Criteria::create()
            ->like('name', 'fo%')
            ->and(Criteria::create()->where('dept_id', 1)->orWhere('dept_id', 2))
            ->not(Criteria::create()->where('deleted', 1));

        $this->assertSame(
            ['name' => 'fo%', 'dept_id' => 1, 'deleted' => 1],
            $criteria->getNamedBindValues()
        );
    }

    public function testNamedBindValuesSkipRawExpressionValues(): void
    {
        $criteria = Criteria::create()
            ->where('status', 'ACTIVE')
            ->expression('created_at > ?', '2026-01-01');

        // 原生表达式的绑定值按位置占位符绑定，没有列名
        $this->assertSame(['status' => 'ACTIVE'], $criteria->getNamedBindValues());
    }

    public function testNamedBindValuesKeepFirstValueOfDuplicatedColumn(): void
    {
        $criteria = Criteria::create()
            ->where('dept_id', 1)
            ->orWhere('dept_id', 2);

        $this->assertSame(['dept_id' => 1], $criteria->getNamedBindValues());
    }

    public function testNamedBindValuesMatchQueryExecution(): void
    {
        $criteria = Criteria::create()
            ->where('dept_id', 1)
            ->in('name', ['foo', 'baz']);

        $rows = $this->query($criteria)->fetchAll(\PDO::FETCH_ASSOC);

        $this->assertSame(['dept_id' => 1, 'name' => ['foo', 'baz']], $criteria->getNamedBindValues());
        $this->assertSame(
            [['id' => 1, 'name' => 'foo'], ['id' => 3, 'name' => 'baz']],
            $rows
        );
    }
}
