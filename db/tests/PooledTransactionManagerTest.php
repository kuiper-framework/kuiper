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

use kuiper\db\ConnectionInterface;
use kuiper\db\ConnectionPoolInterface;
use kuiper\db\PooledTransactionManager;
use PHPUnit\Framework\TestCase;

/**
 * 连接池事务管理：从池里取连接执行事务，无论成功失败都必须归还连接.
 */
class PooledTransactionManagerTest extends TestCase
{
    public function testConnectionIsTakenAndReleased(): void
    {
        $connection = $this->createMock(ConnectionInterface::class);
        $connection->method('inTransaction')->willReturn(false);
        $connection->method('beginTransaction')->willReturn(true);
        $connection->method('commit')->willReturn(true);

        $pool = $this->createMock(ConnectionPoolInterface::class);
        $pool->expects($this->once())->method('take')->willReturn($connection);
        $pool->expects($this->once())->method('release')->with($connection);

        $manager = new PooledTransactionManager($pool);

        $this->assertSame('ok', $manager->transaction(static fn (): string => 'ok'));
    }

    public function testConnectionIsReleasedWhenTransactionFails(): void
    {
        $connection = $this->createMock(ConnectionInterface::class);
        $connection->method('inTransaction')->willReturn(false);
        $connection->method('beginTransaction')->willReturn(true);
        $connection->method('rollBack')->willReturn(true);

        $pool = $this->createMock(ConnectionPoolInterface::class);
        $pool->method('take')->willReturn($connection);
        $pool->expects($this->once())->method('release')->with($connection);

        $manager = new PooledTransactionManager($pool);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('boom');

        $manager->transaction(static function (): void {
            throw new \RuntimeException('boom');
        });
    }
}
