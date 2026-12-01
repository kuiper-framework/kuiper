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

namespace kuiper\db\exception;

use kuiper\db\constants\ErrorCode;
use kuiper\db\constants\SqlState;

/**
 * 把 PDOException 按 SQLSTATE / 驱动错误码翻译成领域异常，
 * 无法识别时原样返回.
 */
final class PdoExceptionTranslator
{
    public static function translate(\PDOException $e): \Throwable
    {
        // errorInfo[0] 是 SQLSTATE，getCode() 在部分驱动上可能缺省
        $sqlState = $e->errorInfo[0] ?? $e->getCode();
        if (SqlState::INTEGRITY_CONSTRAINT_VIOLATION === $sqlState) {
            return new DataIntegrityViolationException($e->getMessage(), 0, $e);
        }
        if (SqlState::TRANSACTION_DEADLOCK === $sqlState
            || (isset($e->errorInfo[1]) && in_array($e->errorInfo[1], [ErrorCode::ER_LOCK_WAIT_TIMEOUT, ErrorCode::ER_LOCK_DEADLOCK], true))) {
            return new DeadlockException($e->getMessage(), 0, $e);
        }

        return $e;
    }
}
