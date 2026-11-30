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

namespace kuiper\db\tests\constants;

use kuiper\db\constants\ErrorCode;
use kuiper\db\constants\SqlState;
use PHPUnit\Framework\TestCase;

/**
 * 错误码常量与"可重试"判定.
 */
class ErrorCodeTest extends TestCase
{
    public function testServerLostIsRetryable(): void
    {
        $this->assertTrue(ErrorCode::isRetryable($this->createPdoException(ErrorCode::CR_SERVER_LOST)));
    }

    public function testServerGoneIsRetryable(): void
    {
        $this->assertTrue(ErrorCode::isRetryable($this->createPdoException(ErrorCode::CR_SERVER_GONE_ERROR)));
    }

    public function testOtherErrorCodeIsNotRetryable(): void
    {
        $this->assertFalse(ErrorCode::isRetryable($this->createPdoException(1064)));
    }

    public function testMissingErrorInfoIsNotRetryable(): void
    {
        $this->assertFalse(ErrorCode::isRetryable(new \PDOException('boom')));
    }

    public function testErrorCodeConstantsHaveExpectedValues(): void
    {
        $this->assertSame(2006, ErrorCode::CR_SERVER_GONE_ERROR);
        $this->assertSame(2013, ErrorCode::CR_SERVER_LOST);
    }

    public function testSqlStateConstantsHaveExpectedValues(): void
    {
        $this->assertSame('23000', SqlState::INTEGRITY_CONSTRAINT_VIOLATION);
        $this->assertSame('42S02', SqlState::BAD_TABLE);
    }

    private function createPdoException(int $driverCode): \PDOException
    {
        $exception = new \PDOException('boom');
        $exception->errorInfo = ['HY000', $driverCode, 'boom'];

        return $exception;
    }
}
