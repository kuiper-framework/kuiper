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

namespace kuiper\db\tests\exception;

use kuiper\db\constants\ErrorCode;
use kuiper\db\constants\SqlState;
use kuiper\db\exception\DataIntegrityViolationException;
use kuiper\db\exception\DeadlockException;
use kuiper\db\exception\PdoExceptionTranslator;
use kuiper\db\exception\TransientDataAccessException;
use PHPUnit\Framework\TestCase;

/**
 * PDOException 翻译：完整性约束 -> 非瞬时异常，死锁/锁等待超时 -> 可重试异常.
 */
class PdoExceptionTranslatorTest extends TestCase
{
    public function testIntegrityConstraintViolationIsTranslated(): void
    {
        $e = $this->createPdoException(SqlState::INTEGRITY_CONSTRAINT_VIOLATION, 1062);

        $translated = PdoExceptionTranslator::translate($e);

        $this->assertInstanceOf(DataIntegrityViolationException::class, $translated);
        $this->assertSame($e, $translated->getPrevious());
    }

    public function testDeadlockSqlStateIsTranslated(): void
    {
        $e = $this->createPdoException(SqlState::TRANSACTION_DEADLOCK, ErrorCode::ER_LOCK_DEADLOCK);

        $translated = PdoExceptionTranslator::translate($e);

        $this->assertInstanceOf(DeadlockException::class, $translated);
        $this->assertInstanceOf(TransientDataAccessException::class, $translated);
    }

    public function testLockWaitTimeoutIsTranslatedByDriverCode(): void
    {
        $e = $this->createPdoException('HY000', ErrorCode::ER_LOCK_WAIT_TIMEOUT);

        $this->assertInstanceOf(DeadlockException::class, PdoExceptionTranslator::translate($e));
    }

    public function testUnknownErrorIsReturnedAsIs(): void
    {
        $e = $this->createPdoException('42000', 1064);

        $this->assertSame($e, PdoExceptionTranslator::translate($e));
    }

    private function createPdoException(string $sqlState, int $driverCode): \PDOException
    {
        $e = new \PDOException('pdo error');
        $e->errorInfo = [$sqlState, $driverCode, 'pdo error'];

        return $e;
    }
}
