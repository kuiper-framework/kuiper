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

namespace kuiper\web\ratelimit\Storage;

use kuiper\swoole\concurrency\LockInterface;
use Psr\Cache\CacheItemPoolInterface;

/**
 * 基于 Cache 的速率限制存储.
 *
 * PSR-6 不提供原子递增，increment() 的读-改-写需要互斥保护，
 * 否则协程或多 worker 并发下交替执行会丢计数，实际放行量超过 limit。
 */
class CacheRateLimitStorage implements RateLimitStorageInterface
{
    public function __construct(
        private readonly CacheItemPoolInterface $cache,
        private readonly ?LockInterface $lock = null,
    ) {
    }

    public function increment(string $key, int $step, int $ttl): int
    {
        $this->lock?->lock();
        try {
            $item = $this->cache->getItem($key);
            $cached = $item->get();
            $value = $item->isHit() && is_numeric($cached) ? (int) $cached + $step : $step;

            $item->set($value);
            $item->expiresAfter($ttl);
            $this->cache->save($item);

            return $value;
        } finally {
            $this->lock?->unlock();
        }
    }

    public function get(string $key): ?int
    {
        $item = $this->cache->getItem($key);

        $value = $item->get();

        return $item->isHit() && is_numeric($value) ? (int) $value : null;
    }

    public function reset(string $key): void
    {
        $this->cache->deleteItem($key);
    }
}
