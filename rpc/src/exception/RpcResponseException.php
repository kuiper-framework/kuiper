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

/**
 * Exception representing a JSON-RPC error response.
 * Preserves the full error structure including code and data fields.
 */
class RpcResponseException extends \RuntimeException implements RpcExceptionInterface
{
    public function __construct(
        private readonly int $rpcCode,
        private readonly mixed $rpcData,
        string $message = '',
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public function getRpcCode(): int
    {
        return $this->rpcCode;
    }

    public function getRpcData(): mixed
    {
        return $this->rpcData;
    }
}
