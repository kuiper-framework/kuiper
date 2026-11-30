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
use kuiper\db\TransactionManager;
use PHPUnit\Framework\TestCase;

/**
 * 事务管理：正常路径提交，异常路径回滚并把异常抛给调用方.
 */
class TransactionManagerTest extends TestCase
{
    public function testCallbackResultIsReturnedAndTransactionIsCommitted(): void
    {
        $connection = $this->createMock(ConnectionInterface::class);
        $connection->method('inTransaction')->willReturn(false);
        $connection->expects($this->once())->method('beginTransaction')->willReturn(true);
        $connection->expects($this->once())->method('commit')->willReturn(true);
        $connection->expects($this->never())->method('rollBack');

        $manager = new TransactionManager($connection);

        $this->assertSame('ok', $manager->transaction(static fn (): string => 'ok'));
    }

    public function testConnectionIsPassedToCallback(): void
    {
        $connection = $this->createMock(ConnectionInterface::class);
        $connection->method('inTransaction')->willReturn(false);
        $connection->method('beginTransaction')->willReturn(true);
        $connection->method('commit')->willReturn(true);

        $manager = new TransactionManager($connection);

        $this->assertSame($connection, $manager->transaction(static fn (ConnectionInterface $conn) => $conn));
    }

    public function testFailureRollsBackAndRethrows(): void
    {
        $connection = $this->createMock(ConnectionInterface::class);
        $connection->method('inTransaction')->willReturn(false);
        $connection->method('beginTransaction')->willReturn(true);
        $connection->expects($this->never())->method('commit');
        $connection->expects($this->once())->method('rollBack')->willReturn(true);

        $manager = new TransactionManager($connection);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('boom');

        $manager->transaction(static function (): void {
            throw new \RuntimeException('boom');
        });
    }

    public function testNestedTransactionIsNotStartedAgain(): void
    {
        $connection = $this->createMock(ConnectionInterface::class);
        $connection->method('inTransaction')->willReturn(true);
        $connection->expects($this->never())->method('beginTransaction');
        $connection->expects($this->never())->method('commit');
        $connection->expects($this->never())->method('rollBack');

        $manager = new TransactionManager($connection);

        $this->assertSame('nested', $manager->transaction(static fn (): string => 'nested'));
    }
}
