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
 * RPC 认证失败异常.
 *
 * 由服务端认证中间件（kuiper\rpc\server\middleware\AuthenticationMiddleware）抛出，
 * 表示请求缺少凭据或凭据校验未通过。
 */
class AuthenticationException extends \RuntimeException implements RpcExceptionInterface
{
    public function __construct(
        string $message = '',
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
