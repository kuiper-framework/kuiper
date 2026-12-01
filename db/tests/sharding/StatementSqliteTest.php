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
use kuiper\db\sharding\Strategy;
use kuiper\db\SingleConnectionPool;
use PHPUnit\Framework\TestCase;

/**
 * 分片 Statement 的真实 SQL 路径：按分片字段计算库/表并路由到对应连接（SQLite 内存库）.
 *
 * 说明：每个连接代表一个分片库，两个连接都建有 orders_00 / orders_01 两张分片表，
 * 以便断言数据确实落在被选中的那张分片表上。
 */
class StatementSqliteTest extends TestCase
{
    private Connection $connectionZero;

    private Connection $connectionOne;

    private Cluster $cluster;

    protected function setUp(): void
    {
        $this->connectionZero = new Connection('sqlite::memory:');
        $this->connectionOne = new Connection('sqlite::memory:');
        foreach ([$this->connectionZero, $this->connectionOne] as $connection) {
            $connection->getPdo()->exec(
                'CREATE TABLE orders_00 (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, amount INTEGER)'
            );
            $connection->getPdo()->exec(
                'CREATE TABLE orders_01 (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, amount INTEGER)'
            );
        }

        $strategy = new Strategy();
        $strategy->setDbRule(new HashRule('user_id', 2));
        $strategy->setTableRule(new HashRule('user_id', 2));

        $this->cluster = new Cluster(
            [
                new SingleConnectionPool($this->connectionZero),
                new SingleConnectionPool($this->connectionOne),
            ],
            new QueryFactory('sqlite'),
            new \kuiper\event\NullEventDispatcher()
        );
        $this->cluster->setTableStrategy('orders', $strategy);
    }

    public function testInsertIsRoutedToTheShardTableOfTheSelectedDatabase(): void
    {
        $statement = $this->cluster->insert('orders');
        $statement->shardBy(['user_id' => 5]);
        $statement->cols(['user_id' => 5, 'amount' => 100]);

        $this->assertTrue($statement->execute());
        // user_id=5 -> 库编号 5 % 2 = 1，表编号 5 % 2 = 1
        $this->assertSame(
            [['user_id' => 5, 'amount' => 100]],
            $this->connectionOne->query('SELECT user_id, amount FROM orders_01')->fetchAll(\PDO::FETCH_ASSOC)
        );
        $this->assertSame(
            0,
            $this->connectionOne->query('SELECT count(*) FROM orders_00')->fetchColumn()
        );
        $this->assertSame(
            0,
            $this->connectionZero->query('SELECT count(*) FROM orders_01')->fetchColumn()
        );
    }

    public function testInsertDerivesShardFieldsFromColumns(): void
    {
        $statement = $this->cluster->insert('orders');
        $statement->cols(['user_id' => 4, 'amount' => 200]);

        $this->assertTrue($statement->execute());
        $this->assertSame(['user_id' => 4], array_intersect_key($statement->getShardBy(), ['user_id' => 1]));
        // user_id=4 -> 库编号 0，表编号 0
        $this->assertSame(
            [['user_id' => 4, 'amount' => 200]],
            $this->connectionZero->query('SELECT user_id, amount FROM orders_00')->fetchAll(\PDO::FETCH_ASSOC)
        );
    }

    public function testSelectReadsOnlyFromItsOwnShard(): void
    {
        $this->connectionZero->exec('INSERT INTO orders_00 (user_id, amount) VALUES (2, 20)');
        $this->connectionOne->exec('INSERT INTO orders_01 (user_id, amount) VALUES (5, 50)');

        $statement = $this->cluster->from('orders');
        $statement->shardBy(['user_id' => 5]);
        $statement->select('user_id', 'amount')->where('amount = :amount', ['amount' => 50]);

        $this->assertSame(
            [['user_id' => 5, 'amount' => 50]],
            $statement->query()->fetchAll(\PDO::FETCH_ASSOC)
        );
    }

    public function testUpdateOnlyAffectsItsOwnShard(): void
    {
        $this->connectionZero->exec('INSERT INTO orders_00 (user_id, amount) VALUES (2, 20)');
        $this->connectionOne->exec('INSERT INTO orders_01 (user_id, amount) VALUES (5, 50)');

        $statement = $this->cluster->update('orders');
        $statement->shardBy(['user_id' => 5]);
        $statement->cols(['amount' => 500]);
        $statement->where('user_id = :user_id', ['user_id' => 5]);

        $this->assertTrue($statement->execute());
        $this->assertSame(
            500,
            $this->connectionOne->query('SELECT amount FROM orders_01')->fetchColumn()
        );
        $this->assertSame(
            20,
            $this->connectionZero->query('SELECT amount FROM orders_00')->fetchColumn()
        );
    }

    public function testDeleteOnlyAffectsItsOwnShard(): void
    {
        $this->connectionZero->exec('INSERT INTO orders_00 (user_id, amount) VALUES (2, 20)');
        $this->connectionOne->exec('INSERT INTO orders_01 (user_id, amount) VALUES (5, 50)');

        $statement = $this->cluster->delete('orders');
        $statement->shardBy(['user_id' => 5]);
        $statement->where('user_id = :user_id', ['user_id' => 5]);

        $this->assertTrue($statement->execute());
        $this->assertSame(
            0,
            $this->connectionOne->query('SELECT count(*) FROM orders_01')->fetchColumn()
        );
        $this->assertSame(
            1,
            $this->connectionZero->query('SELECT count(*) FROM orders_00')->fetchColumn()
        );
    }

    public function testWhereWithMultipleShardValuesIsRejected(): void
    {
        // 原实现把数组条件只取首元素并入分片路由：where(['user_id' => [1, 2]])
        // 生成 IN (1, 2) 却只路由到 1 的分区，2 所在分片被静默漏查
        $statement = $this->cluster->from('orders');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must be fanned out per partition');

        $statement->where(['user_id' => [1, 2]]);
    }

    public function testWhereArrayConditionOnNonShardFieldIsIgnoredForRouting(): void
    {
        $this->connectionOne->exec('INSERT INTO orders_01 (user_id, amount) VALUES (5, 50)');

        $statement = $this->cluster->from('orders');
        $statement->shardBy(['user_id' => 5]);
        $statement->select('user_id')->where(['amount' => [50, 60]]);

        $this->assertSame(
            [['user_id' => 5]],
            $statement->query()->fetchAll(\PDO::FETCH_ASSOC)
        );
        $this->assertSame(['user_id' => 5], $statement->getShardBy());
    }

    public function testExecutionWithoutShardFieldsIsRejected(): void
    {
        $statement = $this->cluster->from('orders');
        $statement->select('user_id');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Sharding fields are empty');

        $statement->execute();
    }

    public function testShardByToAnotherDatabaseIsRejected(): void
    {
        $statement = $this->cluster->from('orders');
        $statement->shardBy(['user_id' => 5]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('is not consistent with the previous shardBy() call');

        $statement->shardBy(['user_id' => 6]);
    }

    public function testTableAliasMustBeSetBeforeShardBy(): void
    {
        $statement = $this->cluster->from('orders');
        $statement->shardBy(['user_id' => 5]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('table alias must be set before shardBy');

        $statement->tableAlias('o');
    }

    public function testTableAliasSetBeforeShardByQualifiesTheShardTable(): void
    {
        $statement = $this->cluster->from('orders');
        $statement->tableAlias('o');
        $statement->shardBy(['user_id' => 5]);
        $statement->select('o.user_id');

        $this->assertStringContainsString('"orders_01" AS "o"', $statement->getStatement());
    }

    public function testGettersExposeBaseTableStrategyAndShardFields(): void
    {
        $statement = $this->cluster->from('orders');
        $statement->shardBy(['user_id' => 5]);

        $this->assertSame('orders', $statement->getBaseTable());
        $this->assertSame(['user_id' => 5], $statement->getShardBy());
        $this->assertSame(
            $this->cluster->getTableStrategy('orders'),
            $statement->getTableStrategy()
        );
    }

    public function testMissingShardTableCannotBeAutoCreatedOnSqlite(): void
    {
        $this->markTestSkipped(
            '前置条件：db/src/sharding/Statement.php:156 用 SQLSTATE 42S02（MySQL 的表不存在错误码）'
            .'判断缺表并派发 ShardTableNotExistEvent 以触发自动建表；SQLite 缺表时 SQLSTATE 为 HY000，'
            .'该分支不会命中。自动建表重试路径需要 MySQL 语义，SQLite 无法离线覆盖。'
        );
    }
}
