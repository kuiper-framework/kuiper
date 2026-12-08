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
 * RPC 速率限制异常.
 *
 * 由服务端速率限制中间件（kuiper\rpc\server\middleware\RateLimitMiddleware）抛出，
 * 表示客户端的请求频率超过了配置的上限。
 */
class RateLimitExceededException extends \RuntimeException implements RpcExceptionInterface
{
    /**
     * @param string     $message    异常描述
     * @param int|null   $retryAfter 建议的等待秒数，null 表示未知
     * @param int        $code       异常码
     * @param \Throwable $previous   上一个异常
     */
    public function __construct(
        string $message = '',
        private readonly ?int $retryAfter = null,
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * 返回建议的等待秒数.
     */
    public function getRetryAfter(): ?int
    {
        return $this->retryAfter;
    }
}
