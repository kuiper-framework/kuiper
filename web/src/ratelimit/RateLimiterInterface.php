<?php

declare(strict_types=1);

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace kuiper\web\ratelimit;

use Psr\Http\Message\ServerRequestInterface;

/**
 * 速率限制器接口.
 */
interface RateLimiterInterface
{
    /**
     * 检查请求是否超过速率限制.
     *
     * @param ServerRequestInterface $request HTTP 请求
     */
    public function limit(ServerRequestInterface $request): RateLimitInfo;
}
