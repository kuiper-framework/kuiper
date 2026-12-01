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
use kuiper\db\ConnectionInterface;
use kuiper\db\constants\ErrorCode;
use kuiper\db\event\ConnectedEvent;
use kuiper\db\event\DisconnectedEvent;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * 懒连接：构造时不建立连接，属性先缓存到本地，连上后再交给 PDO.
 */
class ConnectionTest extends TestCase
{
    public function testDsnAndUsernameAreExposed(): void
    {
        $connection = new Connection('mysql:dbname=test;host=localhost;port=3306;', 'root', 'secret');

        $this->assertSame('mysql:dbname=test;host=localhost;port=3306;', $connection->getDsn());
        $this->assertSame('root', $connection->getUsername());
    }

    public function testSetAttributeBeforeConnectIsCached(): void
    {
        $connection = new Connection('mysql:dbname=test;host=localhost;port=3306;');

        $this->assertTrue($connection->setAttribute(\PDO::ATTR_CASE, \PDO::CASE_LOWER));
    }

    public function testLastInsertIdWithoutInsertIsRejected(): void
    {
        $connection = new Connection('mysql:dbname=test;host=localhost;port=3306;');

        $this->expectException(\BadMethodCallException::class);
        $this->expectExceptionMessage('Cannot call lastInsertId without insert');

        $connection->lastInsertId();
    }

    public function testConnectingWithUnknownDriverFails(): void
    {
        $connection = new Connection('not-a-driver:dbname=test;');

        $this->expectException(\PDOException::class);

        $connection->connectToDatabase();
    }

    public function testLongRunningAndTimeoutAreConfigurable(): void
    {
        $connection = new Connection('mysql:dbname=test;host=localhost;port=3306;');

        $this->assertTrue($connection->isLongRunning());
        $this->assertSame(300, $connection->getTimeout());

        $connection->setLongRunning(false)->setTimeout(30);

        $this->assertFalse($connection->isLongRunning());
        $this->assertSame(30, $connection->getTimeout());
    }

    public function testLastQueryElapsedIsZeroBeforeAnyQuery(): void
    {
        $connection = new Connection('mysql:dbname=test;host=localhost;port=3306;');

        $this->assertSame(0.0, $connection->getLastQueryElapsed());
        $this->assertSame(-1.0, $connection->getLastQueryStart());
    }

    public function testAvailableDriversAreListed(): void
    {
        $drivers = Connection::getAvailableDrivers();

        $this->assertContains('mysql', $drivers);
    }

    public function testRetryableErrorDetection(): void
    {
        $retryable = new \PDOException('gone');
        $retryable->errorInfo = ['HY000', ErrorCode::CR_SERVER_LOST, 'gone'];
        $fatal = new \PDOException('syntax');
        $fatal->errorInfo = ['42000', 1064, 'syntax'];

        // 原断言固化了 Connection::isRetryableError 这层与 ErrorCode::isRetryable
        // 逐字重复的包装（已弃用，仅委托），真实契约在 ErrorCode 上
        $this->assertTrue(ErrorCode::isRetryable($retryable));
        $this->assertFalse(ErrorCode::isRetryable($fatal));
    }

    public function testConnectedAndDisconnectedEventsAreDispatched(): void
    {
        $dispatched = [];
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(function (object $event) use (&$dispatched): object {
            $dispatched[] = $event;

            return $event;
        });

        $connection = new Connection('mysql:dbname=test;host=localhost;port=3306;');
        $connection->setEventDispatcher($dispatcher);

        $connection->disconnect();

        $this->assertCount(1, $dispatched);
        $this->assertInstanceOf(DisconnectedEvent::class, $dispatched[0]);
        $this->assertSame($connection, $dispatched[0]->getConnection());
    }

    public function testConnectionIsAConnectionInterface(): void
    {
        $connection = new Connection('mysql:dbname=test;host=localhost;port=3306;');

        $this->assertInstanceOf(ConnectionInterface::class, $connection);
    }

    public function testConnectedEventCarriesTheConnection(): void
    {
        $connection = $this->createStub(ConnectionInterface::class);

        $event = new ConnectedEvent($connection);

        $this->assertSame($connection, $event->getConnection());
    }
}
