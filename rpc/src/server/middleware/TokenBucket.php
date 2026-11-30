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

namespace kuiper\rpc\server\middleware;

/**
 * 令牌桶状态.
 *
 * @internal
 */
final class TokenBucket
{
    public function __construct(
        public float $tokens,
        public float $lastRefillTime,
    ) {
    }
}
