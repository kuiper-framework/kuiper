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

use kuiper\db\Connection;
use kuiper\db\event\ConnectedEvent;
use kuiper\db\event\DisconnectedEvent;
use kuiper\db\event\SqlExecutedEvent;
use kuiper\db\event\SqlPreparedEvent;
use kuiper\db\event\SqlQueriedEvent;
use kuiper\db\event\TimedOutEvent;
use PHPUnit\Framework\TestCase;

/**
 * Connection 的真实连接路径：懒连接、事件派发、事务、超时重连（SQLite 内存库）.
 */
class ConnectionSqliteTest extends TestCase
{
    private ConnectionSqliteRecorder $dispatcher;

    protected function setUp(): void
    {
        $this->dispatcher = new ConnectionSqliteRecorder();
    }

    private function createConnection(): Connection
    {
        $connection = new Connection('sqlite::memory:');
        $connection->setEventDispatcher($this->dispatcher);

        return $connection;
    }

    private function createConnectedConnection(): Connection
    {
        $connection = $this->createConnection();
        $connection->getPdo()->exec(
            'CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)'
        );
        $connection->getPdo()->exec("INSERT INTO users (name) VALUES ('foo'), ('bar')");

        return $connection;
    }

    public function testPdoIsCreatedLazilyAndReused(): void
    {
        $connection = $this->createConnection();

        $pdo = $connection->getPdo();

        $this->assertInstanceOf(\PDO::class, $pdo);
        $this->assertSame($pdo, $connection->getPdo());
    }

    public function testAttributesAreAppliedWhenConnected(): void
    {
        $connection = $this->createConnection();

        $this->assertSame('sqlite', $connection->getAttribute(\PDO::ATTR_DRIVER_NAME));
        $this->assertSame(\PDO::ERRMODE_EXCEPTION, $connection->getAttribute(\PDO::ATTR_ERRMODE));
    }

    public function testExecReturnsAffectedRowsAndDispatchesEvent(): void
    {
        $connection = $this->createConnectedConnection();

        $affected = $connection->exec("INSERT INTO users (name) VALUES ('baz')");

        $this->assertSame(1, $affected);
        $events = $this->filterEvents(SqlExecutedEvent::class);
        $this->assertCount(1, $events);
        $this->assertStringContainsString('INSERT INTO users', $events[0]->getSql());
    }

    public function testExecFailureThrowsPdoException(): void
    {
        $connection = $this->createConnection();

        $this->expectException(\PDOException::class);

        $connection->exec('this is not sql');
    }

    public function testQueryReturnsStatementAndDispatchesEvent(): void
    {
        $connection = $this->createConnectedConnection();

        $statement = $connection->query('SELECT name FROM users ORDER BY id');

        $this->assertInstanceOf(\PDOStatement::class, $statement);
        $this->assertSame(['foo', 'bar'], $statement->fetchAll(\PDO::FETCH_COLUMN));

        $events = $this->filterEvents(SqlQueriedEvent::class);
        $this->assertCount(1, $events);
        $this->assertSame('SELECT name FROM users ORDER BY id', $events[0]->getSql());
        // 原断言固化了 params 语义混乱：事件属性叫 params，实际装的是
        // func_get_args()（首元素是 SQL 本身），现已改名为 getArgs()
        $this->assertSame(['SELECT name FROM users ORDER BY id'], $events[0]->getArgs());
    }

    public function testQueryRejectsNonStringStatement(): void
    {
        // 原实现把非字符串首参静默替换成空串发给数据库执行
        $connection = $this->createConnectedConnection();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('query must be a string');

        $connection->query(null);
    }

    public function testQueryAcceptsFetchModeArguments(): void
    {
        $connection = $this->createConnectedConnection();

        $statement = $connection->query('SELECT name FROM users ORDER BY id', \PDO::FETCH_COLUMN, 0);

        $this->assertSame('foo', $statement->fetch());
    }

    public function testPrepareDispatchesEventAndExecutes(): void
    {
        $connection = $this->createConnectedConnection();

        $statement = $connection->prepare('SELECT name FROM users WHERE name = :name');
        $statement->execute(['name' => 'bar']);

        $this->assertSame([['name' => 'bar']], $statement->fetchAll(\PDO::FETCH_ASSOC));
        $events = $this->filterEvents(SqlPreparedEvent::class);
        $this->assertCount(1, $events);
        $this->assertStringContainsString('WHERE', $events[0]->getSql());
    }

    public function testLastInsertIdIsRejectedBeforeConnecting(): void
    {
        $connection = $this->createConnection();

        $this->expectException(\BadMethodCallException::class);
        $this->expectExceptionMessage('Cannot call lastInsertId without insert');

        $connection->lastInsertId();
    }

    public function testLastInsertIdReturnsRowIdAfterInsert(): void
    {
        $connection = $this->createConnectedConnection();
        $connection->exec("INSERT INTO users (name) VALUES ('baz')");

        $this->assertSame('3', $connection->lastInsertId());
    }

    public function testCommittedTransactionPersists(): void
    {
        $connection = $this->createConnectedConnection();

        $connection->beginTransaction();
        $this->assertTrue($connection->inTransaction());
        $connection->exec("INSERT INTO users (name) VALUES ('tx')");
        $connection->commit();

        $this->assertFalse($connection->inTransaction());
        $this->assertSame(
            3,
            $connection->query('SELECT count(*) FROM users')->fetchColumn()
        );
    }

    public function testRolledBackTransactionReverts(): void
    {
        $connection = $this->createConnectedConnection();

        $connection->beginTransaction();
        $connection->exec("INSERT INTO users (name) VALUES ('tx')");
        $connection->rollBack();

        $this->assertFalse($connection->inTransaction());
        $this->assertSame(
            2,
            $connection->query('SELECT count(*) FROM users')->fetchColumn()
        );
    }

    public function testDisconnectDispatchesEventAndReconnectsOnNextUse(): void
    {
        $connection = $this->createConnectedConnection();
        $firstPdo = $connection->getPdo();

        $connection->disconnect();

        $this->assertCount(1, $this->filterEvents(DisconnectedEvent::class));

        $secondPdo = $connection->getPdo();

        $this->assertNotSame($firstPdo, $secondPdo);
        $this->assertCount(2, $this->filterEvents(ConnectedEvent::class));
    }

    public function testTimedOutConnectionIsReconnected(): void
    {
        $connection = $this->createConnectedConnection();
        $firstPdo = $connection->getPdo();

        $connection->setTimeout(-1);
        $secondPdo = $connection->getPdo();

        $this->assertNotSame($firstPdo, $secondPdo);
        $this->assertCount(1, $this->filterEvents(TimedOutEvent::class));
    }

    public function testOpenTransactionPreventsTimeoutReconnect(): void
    {
        $connection = $this->createConnectedConnection();
        $firstPdo = $connection->getPdo();

        $connection->beginTransaction();
        $connection->setTimeout(-1);

        $this->assertSame($firstPdo, $connection->getPdo());
        $this->assertSame([], $this->filterEvents(TimedOutEvent::class));
    }

    public function testQuoteEscapesStringsAndJoinsLists(): void
    {
        $connection = $this->createConnection();

        $this->assertSame("'it''s'", $connection->quote("it's"));
        $this->assertSame("'a', 'b'", $connection->quote(['a', 'b']));
    }

    public function testToStringShowsNeverForUnconnected(): void
    {
        // 原实现未连接时 connectedAt = -1，__toString 显示 1969-12-31
        $connection = $this->createConnection();

        $this->assertStringEndsWith('connected at never', (string) $connection);
    }

    public function testErrorQueriesDoNotConnect(): void
    {
        // 查询方法不应有建连副作用
        $connection = $this->createConnection();

        $this->assertSame('', $connection->errorCode());
        $this->assertSame(['', null, null], $connection->errorInfo());
    }

    public function testErrorCodeAndErrorInfoExposeDriverState(): void
    {
        $connection = $this->createConnectedConnection();
        $connection->exec('SELECT 1');

        $this->assertSame('00000', $connection->errorCode());
        $this->assertSame('00000', $connection->errorInfo()[0]);
    }

    public function testToStringDescribesTheConnection(): void
    {
        $connection = $this->createConnectedConnection();

        $this->assertStringContainsString('PDO[', (string) $connection);
        $this->assertStringContainsString('connected at', (string) $connection);
    }

    /**
     * @return array<object>
     */
    private function filterEvents(string $eventClass): array
    {
        return array_values(array_filter(
            $this->dispatcher->events,
            static fn (object $event): bool => $event instanceof $eventClass
        ));
    }
}

/**
 * 记录派发过的事件，供断言使用.
 */
class ConnectionSqliteRecorder implements \Psr\EventDispatcher\EventDispatcherInterface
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
