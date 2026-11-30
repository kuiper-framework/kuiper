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

use Psr\Cache\CacheItemPoolInterface;

/**
 * 基于 Cache 的速率限制存储.
 */
class CacheRateLimitStorage implements RateLimitStorageInterface
{
    public function __construct(
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    public function increment(string $key, int $step, int $ttl): int
    {
        $item = $this->cache->getItem($key);
        $cached = $item->get();
        $value = $item->isHit() && is_numeric($cached) ? (int) $cached + $step : $step;

        $item->set($value);
        $item->expiresAfter($ttl);
        $this->cache->save($item);

        return $value;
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
