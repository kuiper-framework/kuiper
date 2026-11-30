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

use kuiper\db\Connection;
use kuiper\db\ConnectionInterface;
use kuiper\db\ConnectionPoolInterface;
use kuiper\db\SingleConnectionPool;
use kuiper\db\sharding\ClusterConnectionPool;
use PHPUnit\Framework\TestCase;

/**
 * ClusterConnectionPool：按已选定的分片编号把 take/release 路由到对应连接池.
 */
class ClusterConnectionPoolTest extends TestCase
{
    public function testConnectionIdStartsUnset(): void
    {
        $pool = new ClusterConnectionPool([new SingleConnectionPool(new Connection('sqlite::memory:'))]);

        $this->assertFalse($pool->hasConnection());
    }

    public function testGetConnectionIdRequiresSelection(): void
    {
        $pool = new ClusterConnectionPool([new SingleConnectionPool(new Connection('sqlite::memory:'))]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Connection id not set yet');

        $pool->getConnectionId();
    }

    public function testTakeRequiresConnectionSelection(): void
    {
        $pool = new ClusterConnectionPool([new SingleConnectionPool(new Connection('sqlite::memory:'))]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('connection id not set');

        $pool->take();
    }

    public function testSetConnectionIdRejectsOutOfRangeValues(): void
    {
        $pool = new ClusterConnectionPool([
            new SingleConnectionPool(new Connection('sqlite::memory:')),
            new SingleConnectionPool(new Connection('sqlite::memory:')),
        ]);

        try {
            $pool->setConnectionId(-1);
            $this->fail('negative id should be rejected');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('invalid connection id -1', $e->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid connection id 2');

        $pool->setConnectionId(2);
    }

    public function testEmptyPoolListRejectsAnyConnectionId(): void
    {
        $pool = new ClusterConnectionPool([]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid connection id 0');

        $pool->setConnectionId(0);
    }

    public function testSetConnectionIdMarksPoolAsSelected(): void
    {
        $pool = new ClusterConnectionPool([new SingleConnectionPool(new Connection('sqlite::memory:'))]);
        $pool->setConnectionId(0);

        $this->assertTrue($pool->hasConnection());
        $this->assertSame(0, $pool->getConnectionId());
    }

    public function testTakeAndReleaseRouteToTheSelectedPool(): void
    {
        $connection = new Connection('sqlite::memory:');
        $first = $this->createMock(ConnectionPoolInterface::class);
        $second = $this->createMock(ConnectionPoolInterface::class);
        $second->expects($this->once())->method('take')->willReturn($connection);
        $second->expects($this->once())->method('release')->with($connection);

        $pool = new ClusterConnectionPool([$first, $second]);
        $pool->setConnectionId(1);

        $this->assertSame($connection, $pool->take());
        $pool->release($connection);
    }

    public function testTakeReturnsConnectionOfSelectedPooledDatabase(): void
    {
        $connectionZero = new Connection('sqlite::memory:');
        $connectionOne = new Connection('sqlite::memory:');
        $pool = new ClusterConnectionPool([
            new SingleConnectionPool($connectionZero),
            new SingleConnectionPool($connectionOne),
        ]);
        $pool->setConnectionId(1);

        $connection = $pool->take();

        $this->assertInstanceOf(ConnectionInterface::class, $connection);
        $this->assertSame($connectionOne, $connection);
    }
}
