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

namespace kuiper\http\client;

/**
 * HTTP 客户端调用失败.
 *
 * 连接失败或服务端返回 4xx/5xx 时抛出，原始的 Guzzle 异常通过 getPrevious() 取得。
 */
class HttpClientException extends \RuntimeException
{
    public function __construct(string $message = '', ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
