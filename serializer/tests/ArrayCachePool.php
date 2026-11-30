<?php

declare(strict_types=1);

namespace kuiper\serializer;

use kuiper\cache\ArrayCache;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;

use DateInterval;

/**
 * Simple adapter to wrap ArrayCache (PSR-16) to CacheItemPoolInterface (PSR-6).
 */
class ArrayCachePool implements CacheItemPoolInterface
{
    private ArrayCache $cache;
    private array $deferred = [];

    public function __construct(ArrayCache $cache)
    {
        $this->cache = $cache;
    }

    public function getArrayCache(): ArrayCache
    {
        return $this->cache;
    }

    public function getItem(string $key): CacheItemInterface
    {
        $value = $this->cache->get($key);
        return new ArrayCacheItem($key, $value, $value !== null);
    }

    public function getItems(array $keys = []): array
    {
        $items = [];
        foreach ($keys as $key) {
            $items[$key] = $this->getItem($key);
        }
        return $items;
    }

    public function hasItem(string $key): bool
    {
        return $this->cache->has($key);
    }

    public function clear(): bool
    {
        $this->cache->clear();
        $this->deferred = [];
        return true;
    }

    public function deleteItem(string $key): bool
    {
        return $this->cache->delete($key);
    }

    public function deleteItems(array $keys): bool
    {
        foreach ($keys as $key) {
            $this->cache->delete($key);
        }
        return true;
    }

    public function save(CacheItemInterface $item): bool
    {
        $ttl = $item->getExpiresAfter();
        if ($ttl instanceof DateInterval) {
            $seconds = $ttl->s;
        } else {
            $seconds = $ttl ?? null;
        }
        $this->cache->set($item->getKey(), $item->get(), $seconds);
        return true;
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        $this->deferred[] = $item;
        return true;
    }

    public function commit(): bool
    {
        foreach ($this->deferred as $item) {
            $this->save($item);
        }
        $this->deferred = [];
        return true;
    }
}
