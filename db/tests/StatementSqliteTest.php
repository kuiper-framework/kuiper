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
use Aura\SqlQuery\QueryInterface;
use kuiper\db\Connection;
use kuiper\db\event\StatementQueriedEvent;
use kuiper\db\exception\DataIntegrityViolationException;
use kuiper\db\PlaceholderNormalizerTrait;
use kuiper\db\QueryBuilder;
use kuiper\db\SingleConnectionPool;
use kuiper\db\Statement;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Statement 的真实 SQL 执行路径：查询、写入、受影响行数、参数绑定（SQLite 内存库）.
 *
 * 说明：SQLite 通过 `sqlite::memory:` 建库，每个用例自建表、自备数据、用完即弃。
 * 条件覆盖命名占位符（`:name`）与 "?" 位置占位符两种绑定方式。
 */
class StatementSqliteTest extends TestCase
{
    use PlaceholderNormalizerTrait;

    private SingleConnectionPool $pool;

    private QueryBuilder $builder;

    private StatementSqliteRecorder $dispatcher;

    protected function setUp(): void
    {
        $this->pool = new SingleConnectionPool(new Connection('sqlite::memory:'));
        $this->dispatcher = new StatementSqliteRecorder();
        $this->builder = new QueryBuilder($this->pool, new QueryFactory('sqlite'));
        $this->builder->setEventDispatcher($this->dispatcher);

        $this->pool->take()->getPdo()->exec(
            'CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, status INTEGER DEFAULT 0, created_at TEXT)'
        );
    }

    private function seed(): void
    {
        $this->pool->take()->getPdo()->exec(
            "INSERT INTO users (name, status) VALUES ('foo', 1), ('bar', 2), ('baz', 3)"
        );
    }

    /**
     * 取归一化占位符后的 SQL，避免断言依赖 aura/sqlquery 的占位符写法.
     */
    private function sql(Statement $statement): string
    {
        return $this->normalizePlaceholders($statement->getStatement());
    }

    public function testSelectReturnsRows(): void
    {
        $this->seed();

        $statement = $this->builder->from('users')
            ->select('id', 'name')
            ->where('status = :status', ['status' => 2])
            ->query();

        // 注：SQLite 驱动对 SELECT 语句的 rowCount() 恒为 0，行数语义只在写语句上可靠
        $this->assertSame([['id' => 2, 'name' => 'bar']], $statement->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function testFetchIteratesRowsUntilNoMoreRows(): void
    {
        $this->seed();

        $statement = $this->builder->from('users')->select('name')->query();

        $names = [];
        while (false !== ($row = $statement->fetch(\PDO::FETCH_ASSOC))) {
            $names[] = $row['name'];
        }

        $this->assertSame(['foo', 'bar', 'baz'], $names);
    }

    public function testFetchColumnReturnsFirstColumnValue(): void
    {
        $this->seed();

        $statement = $this->builder->from('users')->select('name')->query();

        $this->assertSame('foo', $statement->fetchColumn());
        $this->assertSame('bar', $statement->fetchColumn(0));
    }

    public function testInsertReturnsTrueAndExposesLastInsertId(): void
    {
        $statement = $this->builder->insert('users')->cols(['name' => 'qux', 'status' => 9]);

        $this->assertTrue($statement->execute());
        $this->assertSame('1', $statement->getLastInsertId());
        $this->assertSame(
            1,
            $this->pool->take()->getPdo()->query('SELECT count(*) FROM users')->fetchColumn()
        );
    }

    public function testLastInsertIdIsNullBeforeAnyInsert(): void
    {
        $statement = $this->builder->from('users')->select('id');

        $this->assertNull($statement->getLastInsertId());
    }

    public function testMultiRowInsertPersistsEveryRow(): void
    {
        $statement = $this->builder->insert('users');
        $statement->addRow(['name' => 'a', 'status' => 1]);
        $statement->addRow(['name' => 'b', 'status' => 2]);

        $this->assertTrue($statement->execute());
        $this->assertSame(
            ['a', 'b'],
            $this->pool->take()->getPdo()->query('SELECT name FROM users ORDER BY name')->fetchAll(\PDO::FETCH_COLUMN)
        );
    }

    public function testUpdateReportsNumberOfAffectedRows(): void
    {
        $this->seed();

        $statement = $this->builder->update('users')
            ->cols(['status' => 42])
            // 绑定按名字合并，SET 与 WHERE 的占位符不能同名，否则互相覆盖
            ->where('name = :name', ['name' => 'foo']);

        $this->assertTrue($statement->execute());
        $this->assertSame(1, $statement->rowCount());
        $this->assertSame(
            42,
            $this->pool->take()->getPdo()->query('SELECT status FROM users WHERE name = \'foo\'')->fetchColumn()
        );
    }

    public function testDeleteReportsNumberOfAffectedRows(): void
    {
        $this->seed();

        $statement = $this->builder->delete('users')
            ->where('status = :status', ['status' => 3]);

        $this->assertTrue($statement->execute());
        $this->assertSame(1, $statement->rowCount());
        $this->assertSame(
            2,
            $this->pool->take()->getPdo()->query('SELECT count(*) FROM users')->fetchColumn()
        );
    }

    public function testLimitAndOffsetPageThroughRows(): void
    {
        $this->seed();

        $statement = $this->builder->from('users')
            ->select('name')
            ->orderBy(['id' => 'ASC'])
            ->limit(2)
            ->offset(1)
            ->query();

        $this->assertSame([['name' => 'bar'], ['name' => 'baz']], $statement->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function testOrWhereCombinesTwoNamedPlaceholderConditions(): void
    {
        $this->seed();

        $statement = $this->builder->from('users')
            ->select('name')
            ->where('name = :first', ['first' => 'foo'])
            ->orWhere('name = :second', ['second' => 'baz'])
            ->query();

        $this->assertSame(
            [['name' => 'foo'], ['name' => 'baz']],
            $statement->fetchAll(\PDO::FETCH_ASSOC)
        );
    }

    public function testGroupByAndHavingAreExecuted(): void
    {
        $this->seed();

        $statement = $this->builder->from('users')
            ->select('status', 'count(*) as total')
            ->groupBy(['status'])
            ->having('count(*) > :min', ['min' => 0])
            ->query();

        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);

        $this->assertCount(3, $rows);
        $this->assertSame(['status' => 1, 'total' => 1], $rows[0]);
    }

    public function testDateTimeBoundValueIsFormattedBeforeInsert(): void
    {
        $statement = $this->builder->insert('users')
            ->cols(['name' => 'timed', 'created_at' => new \DateTimeImmutable('2024-01-02 03:04:05')]);

        $this->assertTrue($statement->execute());
        $this->assertSame(
            '2024-01-02 03:04:05',
            $this->pool->take()->getPdo()->query('SELECT created_at FROM users WHERE name = \'timed\'')->fetchColumn()
        );
    }

    public function testInClauseBuildsPlaceholderList(): void
    {
        $statement = $this->builder->from('users')->select('id')->in('id', [1, 2]);

        $this->assertStringContainsString('IN (?,?)', $this->sql($statement));
    }

    public function testNotInClauseBuildsPlaceholderList(): void
    {
        $statement = $this->builder->from('users')->select('id')->notIn('id', [1, 2]);

        $this->assertStringContainsString('not IN (?,?)', $this->sql($statement));
    }

    public function testLikeClauseBuildsLikeCondition(): void
    {
        $statement = $this->builder->from('users')->select('id')->like('name', 'fo%');

        $this->assertStringContainsString('LIKE', $statement->getStatement());
        $this->assertSame(['fo%'], array_values($statement->getBindValues()));
    }

    public function testSelectConvertsNonStringColumnNames(): void
    {
        // aura/sqlquery 7.x 把 cols()/groupBy() 的元素类型收窄为 string（运行时
        // 遇到非字符串直接抛异常），Statement 把数字/Stringable 列名统一转成字符串
        $stringable = new class implements \Stringable {
            public function __toString(): string
            {
                return 'created_at';
            }
        };
        $statement = $this->builder->from('users')->select('id', 2, $stringable);

        $sql = $this->sql($statement);
        $this->assertStringContainsString('id', $sql);
        $this->assertStringContainsString('2', $sql);
        $this->assertStringContainsString('created_at', $sql);
    }

    public function testSelectRejectsNonScalarColumnName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Column name must be a string, got array');

        $this->builder->from('users')->select(['id']);
    }

    public function testGroupByConvertsNonStringColumnNames(): void
    {
        $statement = $this->builder->from('users')->select('id')->groupBy(['status', 1]);

        $sql = $this->sql($statement);
        $this->assertStringContainsString('GROUP BY', $sql);
        $this->assertStringContainsString('status', $sql);
        $this->assertStringContainsString('1', $sql);
    }

    public function testEmptyValueListIsRejectedForInAndNotIn(): void
    {
        foreach (['in', 'notIn', 'orIn', 'orNotIn'] as $method) {
            try {
                $this->builder->from('users')->{$method}('id', []);
                $this->fail(sprintf('%s() should reject an empty value list', $method));
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('Cannot bind empty value for in statement', $e->getMessage());
            }
        }
    }

    public function testWhereWithArrayConditionBuildsConjunction(): void
    {
        $statement = $this->builder->from('users')->select('id')->where(['status' => 1, 'name' => 'foo']);

        $this->assertStringContainsString('(status=? AND name=?)', $this->sql($statement));
    }

    public function testOrWhereWithArrayConditionIsAppendedAsDisjunction(): void
    {
        $statement = $this->builder->from('users')
            ->select('id')
            ->where(['status' => 1])
            ->orWhere(['name' => 'foo']);

        $this->assertStringContainsString('OR (name=?)', $this->sql($statement));
    }

    public function testOrWhereRejectsInOperatorInArrayCondition(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('orWhere does not support in operator yet');

        $this->builder->from('users')->orWhere(['status' => [1, 2]]);
    }

    public function testWhereRejectsUnsupportedConditionType(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected array or string, got integer');

        $this->builder->from('users')->where(123);
    }

    public function testRowCountBeforeExecutionIsRejected(): void
    {
        $statement = $this->builder->from('users')->select('id');

        $this->expectException(\BadMethodCallException::class);
        $this->expectExceptionMessage('statement is not available');

        $statement->rowCount();
    }

    public function testFetchAfterExecutionIsAvailable(): void
    {
        $this->seed();

        $statement = $this->builder->from('users')->select('name')->query();

        $this->assertSame(['name' => 'foo'], $statement->fetch(\PDO::FETCH_ASSOC));
    }

    public function testCloseInvalidatesTheExecutedStatement(): void
    {
        $this->seed();

        $statement = $this->builder->from('users')->select('name')->query();
        $statement->close();

        $this->expectException(\BadMethodCallException::class);
        $this->expectExceptionMessage('statement is not available');

        $statement->fetch();
    }

    public function testCloseIsIdempotent(): void
    {
        $this->seed();

        $statement = $this->builder->from('users')->select('name')->query();
        $statement->close();
        $statement->close();

        $this->assertTrue(true);
    }

    public function testToStringReturnsGeneratedSql(): void
    {
        $statement = $this->builder->from('users')->select('id');

        $this->assertStringContainsString('SELECT', (string) $statement);
        $this->assertSame($statement->getStatement(), (string) $statement);
    }

    public function testUseIndexIsRejectedForNonSelectQuery(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot not call use index for');

        $this->builder->update('users')->useIndex('idx_name');
    }

    public function testUseIndexRequiresTableToBeSet(): void
    {
        $statement = new Statement(
            $this->pool,
            (new QueryFactory('sqlite'))->newSelect(),
            $this->dispatcher
        );

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('table is not set');

        $statement->useIndex('idx_name');
    }

    public function testTableRejectsUnknownQueryType(): void
    {
        $statement = new Statement($this->pool, $this->createMock(QueryInterface::class), $this->dispatcher);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('unknown query type');

        $statement->table('users');
    }

    public function testSuccessfulQueryDispatchesStatementQueriedEvent(): void
    {
        $this->seed();

        $this->builder->from('users')->select('id')->query();

        $events = array_values(array_filter(
            $this->dispatcher->events,
            static fn (object $event): bool => $event instanceof StatementQueriedEvent
        ));

        $this->assertCount(1, $events);
        $this->assertNull($events[0]->getException());
    }

    public function testFailedQueryDispatchesStatementQueriedEventWithException(): void
    {
        $this->expectException(\PDOException::class);

        try {
            $this->builder->from('missing_table')->select('id')->query();
        } finally {
            $events = array_values(array_filter(
                $this->dispatcher->events,
                static fn (object $event): bool => $event instanceof StatementQueriedEvent
            ));

            $this->assertCount(1, $events);
            $this->assertInstanceOf(\PDOException::class, $events[0]->getException());
        }
    }

    public function testWithConnectionExposesThePooledConnection(): void
    {
        $connection = null;

        $this->builder->from('users')->withConnection(function ($conn) use (&$connection): void {
            $connection = $conn;
        });

        $this->assertSame($this->pool->take(), $connection);
    }

    public function testQuestionMarkPlaceholderQueriesAreExecuted(): void
    {
        $this->seed();

        $statement = $this->builder->from('users')
            ->select('id', 'name')
            ->where('status = ?', 1)
            ->query();

        $this->assertSame([['id' => 1, 'name' => 'foo']], $statement->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function testQuestionMarkInsideSqlLiteralIsNotRewritten(): void
    {
        $this->seed();

        // SQL 字面量里的 "?" 不能被改写成命名占位符（否则字面量值被破坏）
        $statement = $this->builder->from('users')
            ->select('name')
            ->where("name = 'ba?baz' AND id = ?", 2)
            ->query();

        // 字面量 'ba?baz' 不匹配任何行的 name，但查询必须正确执行
        $this->assertSame([], $statement->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function testInWithQuestionMarkInsideLiteralValues(): void
    {
        $this->seed();

        // kuiper 在交给 aura 之前就把数组绑定值展开成多个 ? 占位符：
        // name IN (?, ?)，'a?b' 作为绑定值传入，其字面量里的 "?" 不能被改写
        $statement = $this->builder->from('users')
            ->select('name')
            ->in('name', ['a?b', 'foo'])
            ->query();

        $this->assertSame([['name' => 'foo']], $statement->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function testWhereBindsEveryPositionalArgument(): void
    {
        $this->seed();

        // where($cond, $v1, $v2) 的第二个标量曾被丢弃，只剩第一个绑定值
        $statement = $this->builder->from('users')
            ->select('name')
            ->where('status = ? AND id = ?', 1, 1)
            ->query();

        $this->assertSame(['foo'], $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testInClauseBindsPositionalValues(): void
    {
        $this->seed();

        $statement = $this->builder->from('users')
            ->select('name')
            ->in('id', [1, 3])
            ->query();

        $this->assertSame(['foo', 'baz'], $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testNotInClauseBindsPositionalValues(): void
    {
        $this->seed();

        $statement = $this->builder->from('users')
            ->select('name')
            ->notIn('id', [1])
            ->query();

        $this->assertSame(['bar', 'baz'], $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testLikeClauseBindsPositionalValue(): void
    {
        $this->seed();

        $statement = $this->builder->from('users')
            ->select('name')
            ->like('name', 'ba%')
            ->query();

        $this->assertSame(['bar', 'baz'], $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testArrayConditionBindsPositionalValues(): void
    {
        $this->seed();

        $statement = $this->builder->from('users')
            ->select('name')
            ->where(['status' => 1, 'name' => 'foo'])
            ->query();

        $this->assertSame(['foo'], $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testArrayConditionWithInOperatorBindsValues(): void
    {
        $this->seed();

        $statement = $this->builder->from('users')
            ->select('name')
            ->where(['status' => [1, 2]])
            ->query();

        $this->assertSame(['foo', 'bar'], $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testMultiplePositionalClausesKeepTheirBindingOrder(): void
    {
        $this->seed();

        // 多次条件调用各自分配绑定序号，Aura 的按调用计数会互相覆盖
        $statement = $this->builder->from('users')
            ->select('name')
            ->in('status', [1, 2])
            ->where(['id' => 2])
            ->query();

        $this->assertSame(['bar'], $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testNamedAndPositionalConditionsCanBeMixed(): void
    {
        $this->seed();

        $statement = $this->builder->from('users')
            ->select('name')
            ->where('name = :name', ['name' => 'baz'])
            ->in('id', [2, 3])
            ->query();

        $this->assertSame(['baz'], $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testUpdateWithNamedColumnsAndPositionalCondition(): void
    {
        $this->seed();

        // SET 段是命名占位符（:status），WHERE 段是 "?" 占位符，两类混用时必须都能绑对
        $statement = $this->builder->update('users')
            ->cols(['status' => 42])
            ->where('name = ?', 'foo');

        $this->assertTrue($statement->execute());
        $this->assertSame(1, $statement->rowCount());
        $this->assertSame(
            42,
            $this->pool->take()->getPdo()->query('SELECT status FROM users WHERE name = \'foo\'')->fetchColumn()
        );
    }

    public function testUpdateSetBindsScalarValuesInsteadOfInliningThem(): void
    {
        $this->seed();

        // aura/sqlquery 7.x 把 set() 的值参数收窄为 ?string，且两版 aura 都把值内联进
        // SQL；标量值必须改走绑定层（占位符 + bindValues），原值不进 SQL 文本
        $statement = $this->builder->update('users')
            ->set('status', 42)
            ->where('name = ?', 'foo');

        $this->assertStringNotContainsString('42', $this->sql($statement));
        $this->assertTrue($statement->execute());
        $this->assertSame(1, $statement->rowCount());
        $this->assertSame(
            42,
            $this->pool->take()->getPdo()->query('SELECT status FROM users WHERE name = \'foo\'')->fetchColumn()
        );
    }

    public function testUpdateSetBindsBooleanValuesAsZeroAndOne(): void
    {
        $this->seed();

        // PDO 以 PARAM_STR 绑定布尔值会把 false 写成空字符串，必须按 0/1 绑定
        $this->builder->update('users')->set('status', true)->where('name = ?', 'foo')->execute();
        $this->builder->update('users')->set('status', false)->where('name = ?', 'bar')->execute();

        $pdo = $this->pool->take()->getPdo();
        $this->assertSame([['foo', '1'], ['bar', '0']], $pdo->query(
            'SELECT name, CAST(status AS TEXT) FROM users WHERE status IN (0, 1) ORDER BY id'
        )->fetchAll(\PDO::FETCH_NUM));
    }

    public function testUpdateSetBindsNullAsSqlNull(): void
    {
        $this->seed();

        $statement = $this->builder->update('users')
            ->set('status', null)
            ->where('name = ?', 'foo');

        $this->assertTrue($statement->execute());
        $this->assertNull(
            $this->pool->take()->getPdo()->query('SELECT status FROM users WHERE name = \'foo\'')->fetchColumn()
        );
    }

    public function testUpdateSetKeepsExpressionSemanticsForStrings(): void
    {
        $this->seed();

        // 字符串保持表达式语义：SQL 片段与命名占位符原样交给 aura，不经绑定层
        $statement = $this->builder->update('users')
            ->set('status', 'status + :delta')
            ->where('name = ?', 'baz')
            ->bindValue('delta', 10);

        $this->assertTrue($statement->execute());
        $this->assertSame(
            13,
            $this->pool->take()->getPdo()->query('SELECT status FROM users WHERE name = \'baz\'')->fetchColumn()
        );
    }

    /**
     * 契约测试：set() 的字符串分支是**内联表达式**、非字符串标量走**占位符绑定**.
     *
     * 这条契约与 v0.8 一致（字符串分支从未提供绑定语义），但很容易被误读成
     * 「set() 的值都会绑定」——那会让调用方把用户输入交给 set()，从而引入
     * SQL 注入。因此在此把两条分支的行为都钉死。
     */
    public function testUpdateSetInlinesStringValuesAndBindsScalarValues(): void
    {
        $this->seed();

        // ① 字符串值：按 SQL 表达式语义内联——不转义、不绑定。
        //    set('status', 'abc') 生成 `SET "status" = abc`（abc 是裸拼进 SQL 的
        //    片段，数据库会把它当列名解析），而不是 `SET "status" = 'abc'`。
        $inline = $this->builder->update('users')
            ->set('status', 'abc')
            ->where('name = ?', 'foo');

        $inlineSql = $this->sql($inline);
        $this->assertMatchesRegularExpression('/=\s*abc\b/', $inlineSql);
        $this->assertStringNotContainsString("'abc'", $inlineSql);
        $this->assertStringNotContainsString(':abc', $inlineSql);
        // 字符串分支不产生任何绑定值
        $this->assertArrayNotHasKey('abc', $inline->getBindValues());
        $this->assertArrayNotHasKey('status', $inline->getBindValues());

        // ② 非字符串标量：走 kuiper 自己的绑定层——占位符 + bindValues，
        //    原值不出现在 SQL 文本里。
        $bound = $this->builder->update('users')
            ->set('status', 42)
            ->where('name = ?', 'foo');

        $boundSql = $this->sql($bound);
        $this->assertStringContainsString(':kuiper_kw_set_0', $boundSql);
        $this->assertStringNotContainsString('42', $boundSql);
        $this->assertSame(42, $bound->getBindValues()['kuiper_kw_set_0']);
    }

    public function testIntegrityConstraintViolationIsTranslated(): void
    {
        // 翻译前唯一键/主键冲突原样抛 PDOException，
        // catch (DataIntegrityViolationException) 永远捕不到
        $this->seed();

        $statement = $this->builder->update('users')->cols(['id' => 1])->where('id = 2');

        $this->expectException(DataIntegrityViolationException::class);
        $statement->execute();
    }

    public function testDeleteWithPositionalConditionRemovesOnlyMatchingRows(): void
    {
        $this->seed();

        $statement = $this->builder->delete('users')->where('status = ?', 3);

        $this->assertTrue($statement->execute());
        $this->assertSame(
            2,
            $this->pool->take()->getPdo()->query('SELECT count(*) FROM users')->fetchColumn()
        );
    }
}

/**
 * 记录派发过的事件，供断言使用.
 */
class StatementSqliteRecorder implements EventDispatcherInterface
{
    /**
     * @var array<object>
     */
    public array $events = [];

    public function dispatch(object $event): object
    {
        $this->events[] = $event;

        return $event;
    }
}
