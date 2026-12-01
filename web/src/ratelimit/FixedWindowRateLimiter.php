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

use kuiper\web\ratelimit\Storage\RateLimitStorageInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * 固定窗口速率限制器.
 *
 * 窗口按 floor(now / window) * window 切分，窗口边界处计数重置。
 * 注意：相邻窗口交界处短时间内可能放行最多 2 倍 limit 的请求；
 * 如需平滑窗口，请实现基于请求时间戳集合的滑动窗口限流器。
 */
class FixedWindowRateLimiter implements RateLimiterInterface
{
    /**
     * @param RateLimitStorageInterface   $storage     速率限制存储
     * @param RequestKeyResolverInterface $keyResolver 键解析器
     * @param int                         $window      时间窗口大小（秒）
     * @param int                         $limit       时间窗口内允许的最大请求数
     */
    public function __construct(
        private readonly RateLimitStorageInterface $storage,
        private readonly RequestKeyResolverInterface $keyResolver,
        private readonly int $window = 60,
        private readonly int $limit = 100,
    ) {
    }

    public function limit(ServerRequestInterface $request): RateLimitInfo
    {
        $now = microtime(true);
        $windowStart = (int) floor($now / $this->window) * $this->window;

        $windowKey = $this->keyResolver->resolve($request).':'.$windowStart;
        $count = $this->storage->increment($windowKey, 1, $this->window);

        $remaining = max(0, $this->limit - $count);
        $allowed = $count <= $this->limit;
        $reset = (int) ceil($windowStart + $this->window);

        return new RateLimitInfo($allowed, $this->limit, $remaining, $reset);
    }
}
