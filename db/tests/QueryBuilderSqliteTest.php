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
use Aura\SqlQuery\Sqlite\Select;
use kuiper\db\Connection;
use kuiper\db\QueryBuilder;
use kuiper\db\SingleConnectionPool;
use kuiper\db\StatementInterface;
use PHPUnit\Framework\TestCase;

/**
 * QueryBuilder 的真实 SQL 路径：驱动探测、语句创建与 SQLite 内存库上的读写闭环.
 */
class QueryBuilderSqliteTest extends TestCase
{
    private SingleConnectionPool $pool;

    protected function setUp(): void
    {
        $this->pool = new SingleConnectionPool(new Connection('sqlite::memory:'));
        $this->pool->take()->getPdo()->exec(
            'CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, status INTEGER DEFAULT 0)'
        );
        $this->pool->take()->getPdo()->exec(
            "INSERT INTO users (name, status) VALUES ('foo', 1), ('bar', 2)"
        );
    }

    private function createBuilder(): QueryBuilder
    {
        $builder = new QueryBuilder($this->pool, new QueryFactory('sqlite'));
        $builder->setEventDispatcher(new \kuiper\event\NullEventDispatcher());

        return $builder;
    }

    public function testDriverIsDetectedFromTheConnectionPool(): void
    {
        // 不显式传入 QueryFactory 时，按连接的 PDO 驱动名选择方言
        $builder = new QueryBuilder($this->pool, null);
        $builder->setEventDispatcher(new \kuiper\event\NullEventDispatcher());

        $this->assertInstanceOf(Select::class, $builder->getQueryFactory()->newSelect());
    }

    public function testFromCreatesSelectStatementForTheTable(): void
    {
        $statement = $this->createBuilder()->from('users')->select('id');

        $this->assertInstanceOf(StatementInterface::class, $statement);
        $this->assertStringContainsString('"users"', $statement->getStatement());
    }

    public function testSelectRoundTripReturnsPersistedRows(): void
    {
        $statement = $this->createBuilder()
            ->from('users')
            ->select('name')
            ->where('status = :status', ['status' => 1])
            ->query();

        $this->assertSame([['name' => 'foo']], $statement->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function testInsertRoundTripPersistsTheRow(): void
    {
        $builder = $this->createBuilder();

        $this->assertTrue($builder->insert('users')->cols(['name' => 'new', 'status' => 5])->execute());
        $this->assertSame(
            5,
            $this->pool->take()->getPdo()->query("SELECT status FROM users WHERE name = 'new'")->fetchColumn()
        );
    }

    public function testUpdateRoundTripAppliesTheChange(): void
    {
        $builder = $this->createBuilder();

        $statement = $builder->update('users')->cols(['status' => 7])->where('name = :name', ['name' => 'bar']);
        $this->assertTrue($statement->execute());
        $this->assertSame(
            7,
            $this->pool->take()->getPdo()->query("SELECT status FROM users WHERE name = 'bar'")->fetchColumn()
        );
    }

    public function testDeleteRoundTripRemovesTheRow(): void
    {
        $builder = $this->createBuilder();

        $statement = $builder->delete('users')->where('name = :name', ['name' => 'foo']);
        $this->assertTrue($statement->execute());
        $this->assertSame(
            1,
            $this->pool->take()->getPdo()->query('SELECT count(*) FROM users')->fetchColumn()
        );
    }

    public function testEventDispatcherIsRequiredBeforeCreatingStatements(): void
    {
        $builder = new QueryBuilder($this->pool, new QueryFactory('sqlite'));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Event dispatcher is not set');

        $builder->from('users');
    }

    public function testConnectionPoolIsExposed(): void
    {
        $this->assertSame($this->pool, $this->createBuilder()->getConnectionPool());
    }
}
