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

    public function testPdoDriverErrorCodeIsDisconnect(): void
    {
        $this->assertTrue(ErrorCode::isDisconnectError($this->createPdoException(ErrorCode::CR_SERVER_GONE_ERROR)));
        $this->assertTrue(ErrorCode::isDisconnectError($this->createPdoException(ErrorCode::CR_SERVER_LOST)));
    }

    public function testPdoNonDisconnectErrorIsNotDisconnect(): void
    {
        // 认证失败 / 语法错误等业务侧错误不是断连，不参与重连判定
        $this->assertFalse(ErrorCode::isDisconnectError($this->createPdoException(1045)));
        $this->assertFalse(ErrorCode::isDisconnectError($this->createPdoException(1064)));
    }

    public function testPdoExceptionWithoutDriverCodeFallsBackToMessage(): void
    {
        // PDOException 的 errorInfo 可能缺驱动码（message 形式兜底）
        $this->assertTrue(ErrorCode::isDisconnectError(new \PDOException('SQLSTATE[HY000] [2006] MySQL server has gone away')));
        $this->assertFalse(ErrorCode::isDisconnectError(new \PDOException('boom')));
    }

    public function testMysqlndWarningErrorExceptionIsDisconnect(): void
    {
        // mysqlnd 读到服务端 FIN 后的乱序包告警，被应用全局 error handler
        // 升级成 ErrorException（非 PDOException）——packagist-proxy 现场
        $this->assertTrue(ErrorCode::isDisconnectError(
            new \ErrorException('Packets out of order. Expected 1 received 0. Packet size=145')
        ));
        $this->assertTrue(ErrorCode::isDisconnectError(
            new \ErrorException('PDO::prepare(): MySQL server has gone away')
        ));
    }

    public function testLostConnectionMessageIsDisconnect(): void
    {
        $this->assertTrue(ErrorCode::isDisconnectError(
            new \ErrorException('PDO::query(): Lost connection to MySQL server during query')
        ));
    }

    public function testUnrelatedExceptionIsNotDisconnect(): void
    {
        $this->assertFalse(ErrorCode::isDisconnectError(new \RuntimeException('boom')));
        $this->assertFalse(ErrorCode::isDisconnectError(new \ErrorException('undefined variable $foo')));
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
