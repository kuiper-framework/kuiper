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

namespace kuiper\cache;

use kuiper\cache\stash\InvalidArgumentException;
use Psr\Cache\CacheItemPoolInterface;
use Psr\SimpleCache\CacheInterface;

/**
 * PSR-6 cache to PSR-16 Adapter.
 */
class SimpleCache implements CacheInterface
{
    public function __construct(private readonly CacheItemPoolInterface $pool)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function get($key, $default = null): mixed
    {
        $cacheItem = $this->pool->getItem($key);

        return $cacheItem->isHit() ? $cacheItem->get() : $default;
    }

    /**
     * {@inheritDoc}
     */
    public function set($key, $value, $ttl = null): bool
    {
        $cacheItem = $this->pool->getItem($key);
        $cacheItem->set($value);
        if (null !== $ttl) {
            $cacheItem->expiresAfter($ttl);
        }

        return $this->pool->save($cacheItem);
    }

    /**
     * {@inheritDoc}
     */
    public function delete($key): bool
    {
        return $this->pool->deleteItem($key);
    }

    /**
     * {@inheritDoc}
     */
    public function clear(): bool
    {
        return $this->pool->clear();
    }

    /**
     * {@inheritDoc}
     */
    public function getMultiple($keys, $default = null): iterable
    {
        $keys = $this->normalizeKeys($keys);
        $items = $this->pool->getItems($keys);

        $values = [];

        foreach ($items as $key => $item) {
            $values[$key] = $item->isHit() ? $item->get() : $default;
        }

        return $values;
    }

    /**
     * {@inheritDoc}
     *
     * @param iterable<mixed> $values
     */
    public function setMultiple($values, $ttl = null): bool
    {
        if (!\is_array($values) && !$values instanceof \Traversable) {
            throw new InvalidArgumentException(sprintf('Cache values must be array or Traversable, "%s" given.', get_debug_type($values)));
        }
        $ok = true;
        foreach ($values as $key => $value) {
            if (!is_string($key) && !is_int($key)) {
                throw new InvalidArgumentException('Cache key must be string or int, got '.get_debug_type($key));
            }
            $item = $this->pool->getItem((string) $key);
            $item->set($value);
            if (null !== $ttl) {
                $item->expiresAfter($ttl);
            }
            $ok = $this->pool->saveDeferred($item) && $ok;
        }

        return $this->pool->commit() && $ok;
    }

    /**
     * {@inheritDoc}
     */
    public function deleteMultiple($keys): bool
    {
        $keys = $this->normalizeKeys($keys);

        return $this->pool->deleteItems($keys);
    }

    /**
     * {@inheritDoc}
     */
    public function has($key): bool
    {
        return $this->pool->hasItem($key);
    }

    /**
     * Normalize keys to array format.
     *
     * @param iterable<mixed> $keys
     *
     * @return array<string>
     *
     * @throws InvalidArgumentException 键类型不支持时抛出
     *                                  （同时实现 PSR-6 / PSR-16 的 InvalidArgumentException 标记接口）
     */
    private function normalizeKeys(iterable $keys): array
    {
        $normalized = [];
        foreach ($keys as $key) {
            if (!is_string($key) && !is_int($key)) {
                throw new InvalidArgumentException(sprintf('Cache keys must be strings, "%s" given.', get_debug_type($key)));
            }
            $normalized[] = (string) $key;
        }

        return $normalized;
    }
}
