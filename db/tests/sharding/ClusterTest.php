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

namespace kuiper\db\tests\sharding;

use Aura\SqlQuery\QueryFactory;
use kuiper\db\Connection;
use kuiper\db\sharding\Cluster;
use kuiper\db\sharding\rule\HashRule;
use kuiper\db\sharding\Statement as ShardingStatement;
use kuiper\db\sharding\Strategy;
use kuiper\db\sharding\StrategyInterface;
use kuiper\db\SingleConnectionPool;
use PHPUnit\Framework\TestCase;

/**
 * Cluster：按表配置分片策略，并把语句创建委托给分片 Statement.
 */
class ClusterTest extends TestCase
{
    private Cluster $cluster;

    private Strategy $strategy;

    protected function setUp(): void
    {
        $this->strategy = new Strategy();
        $this->strategy->setDbRule(new HashRule('user_id', 2));
        $this->strategy->setTableRule(new HashRule('user_id', 4));

        $this->cluster = new Cluster(
            [
                new SingleConnectionPool(new Connection('sqlite::memory:')),
                new SingleConnectionPool(new Connection('sqlite::memory:')),
            ],
            new QueryFactory('sqlite'),
            new \kuiper\event\NullEventDispatcher()
        );
        $this->cluster->setTableStrategy('orders', $this->strategy);
    }

    public function testFromCreatesShardingStatementForConfiguredTable(): void
    {
        $statement = $this->cluster->from('orders');

        $this->assertInstanceOf(ShardingStatement::class, $statement);
        $this->assertSame('orders', $statement->getBaseTable());
        $this->assertSame($this->strategy, $statement->getTableStrategy());
    }

    public function testInsertUpdateAndDeleteCreateShardingStatements(): void
    {
        foreach (['insert', 'update', 'delete'] as $method) {
            $statement = $this->cluster->{$method}('orders');

            $this->assertInstanceOf(ShardingStatement::class, $statement);
            $this->assertSame('orders', $statement->getBaseTable());
        }
    }

    public function testStatementForUnconfiguredTableIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Table 'invoices' strategy was not configured, call setTableStrategy first");

        $this->cluster->from('invoices');
    }

    public function testGetTableStrategyReturnsConfiguredStrategy(): void
    {
        $this->assertSame($this->strategy, $this->cluster->getTableStrategy('orders'));
    }

    public function testGetTableStrategyForUnknownTableIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Table 'unknown_table' strategy was not configured, call setTableStrategy first");

        $this->cluster->getTableStrategy('unknown_table');
    }

    public function testConnectionPoolIsSelectedById(): void
    {
        $this->assertInstanceOf(SingleConnectionPool::class, $this->cluster->getConnectionPool(0));
        $this->assertInstanceOf(SingleConnectionPool::class, $this->cluster->getConnectionPool(1));
    }

    public function testUnknownConnectionIdIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('unknown connection 5');

        $this->cluster->getConnectionPool(5);
    }

    public function testQueryFactoryIsExposed(): void
    {
        $this->assertInstanceOf(QueryFactory::class, $this->cluster->getQueryFactory());
        $this->assertInstanceOf(\Aura\SqlQuery\Sqlite\Select::class, $this->cluster->getQueryFactory()->newSelect());
    }

    public function testTableStrategyCanBeReplaced(): void
    {
        $another = new Strategy();
        $another->setDbRule(new HashRule('user_id', 3));
        $another->setTableRule(new HashRule('user_id', 3));

        $this->cluster->setTableStrategy('orders', $another);

        $this->assertSame($another, $this->cluster->getTableStrategy('orders'));
        $this->assertInstanceOf(StrategyInterface::class, $this->cluster->getTableStrategy('orders'));
    }
}
