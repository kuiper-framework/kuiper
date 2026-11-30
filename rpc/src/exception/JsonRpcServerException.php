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

namespace kuiper\rpc\exception;

use kuiper\rpc\JsonRpcErrorCode;

/**
 * 带有 JSON-RPC 错误码的服务端异常.
 */
class JsonRpcServerException extends \RuntimeException
{
    public function __construct(
        private readonly JsonRpcErrorCode $errorCode,
        string $message,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $errorCode->value, $previous);
    }

    public function getErrorCode(): JsonRpcErrorCode
    {
        return $this->errorCode;
    }
}
