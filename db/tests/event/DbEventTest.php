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

namespace kuiper\db\tests\event;

use kuiper\db\ConnectionInterface;
use kuiper\db\CrudRepositoryInterface;
use kuiper\db\event\AfterPersistEvent;
use kuiper\db\event\BeforePersistEvent;
use kuiper\db\event\DisconnectedEvent;
use kuiper\db\event\ShardTableNotExistEvent;
use kuiper\db\event\SqlExecutedEvent;
use kuiper\db\event\SqlPreparedEvent;
use kuiper\db\event\SqlQueriedEvent;
use kuiper\db\event\TimedOutEvent;
use kuiper\db\sharding\StatementInterface;
use PHPUnit\Framework\TestCase;

/**
 * db 事件：携带连接/SQL/实体信息，并可通过 stopPropagation 阻断后续监听器.
 */
class DbEventTest extends TestCase
{
    public function testSqlExecutedEventCarriesSql(): void
    {
        $connection = $this->createStub(ConnectionInterface::class);

        $event = new SqlExecutedEvent($connection, 'SELECT 1');

        $this->assertSame($connection, $event->getConnection());
        $this->assertSame('SELECT 1', $event->getSql());
    }

    public function testSqlPreparedEventCarriesSql(): void
    {
        $connection = $this->createStub(ConnectionInterface::class);

        $event = new SqlPreparedEvent($connection, 'SELECT ?');

        $this->assertSame('SELECT ?', $event->getSql());
    }

    public function testSqlQueriedEventCarriesSqlAndParams(): void
    {
        $connection = $this->createStub(ConnectionInterface::class);

        $event = new SqlQueriedEvent($connection, 'SELECT ?', [1]);

        $this->assertSame('SELECT ?', $event->getSql());
        $this->assertSame([1], $event->getParams());
    }

    public function testDisconnectedAndTimedOutEventsCarryConnection(): void
    {
        $connection = $this->createStub(ConnectionInterface::class);

        $this->assertSame($connection, (new DisconnectedEvent($connection))->getConnection());
        $this->assertSame($connection, (new TimedOutEvent($connection))->getConnection());
    }

    public function testPersistEventsCarryRepositoryAndEntity(): void
    {
        $repository = $this->createStub(CrudRepositoryInterface::class);
        $entity = new \stdClass();

        $before = new BeforePersistEvent($repository, $entity);
        $after = new AfterPersistEvent($repository, $entity);

        $this->assertSame($repository, $before->getRepository());
        $this->assertSame($entity, $before->getEntity());
        $this->assertSame($repository, $after->getRepository());
        $this->assertSame($entity, $after->getEntity());
    }

    public function testShardTableNotExistEventTracksTableCreation(): void
    {
        $statement = $this->createStub(StatementInterface::class);

        $event = new ShardTableNotExistEvent($statement, 'orders_01');

        $this->assertSame($statement, $event->getStatement());
        $this->assertSame('orders_01', $event->getTable());
        $this->assertFalse($event->isTableCreated());

        $event->setTableCreated(true);

        $this->assertTrue($event->isTableCreated());
    }

    public function testEventsCanStopPropagation(): void
    {
        $event = new SqlExecutedEvent($this->createStub(ConnectionInterface::class), 'SELECT 1');

        $this->assertFalse($event->isPropagationStopped());

        $event->stopPropagation();

        $this->assertTrue($event->isPropagationStopped());
    }
}
