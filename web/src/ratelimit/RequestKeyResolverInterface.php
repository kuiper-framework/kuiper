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
 * 速率限制键解析器接口.
 */
interface RequestKeyResolverInterface
{
    /**
     * 从请求中解析速率限制键.
     */
    public function resolve(ServerRequestInterface $request): string;
}
