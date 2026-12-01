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
use kuiper\cache\stash\KeyValidator;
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
        $cacheItem = $this->pool->getItem(KeyValidator::normalize($key));

        return $cacheItem->isHit() ? $cacheItem->get() : $default;
    }

    /**
     * {@inheritDoc}
     */
    public function set($key, $value, $ttl = null): bool
    {
        $cacheItem = $this->pool->getItem(KeyValidator::normalize($key));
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
        return $this->pool->deleteItem(KeyValidator::normalize($key));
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
        $keys = KeyValidator::normalizeKeys($keys);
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
            $item = $this->pool->getItem(KeyValidator::normalize($key));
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
        $keys = KeyValidator::normalizeKeys($keys);

        return $this->pool->deleteItems($keys);
    }

    /**
     * {@inheritDoc}
     */
    public function has($key): bool
    {
        return $this->pool->hasItem(KeyValidator::normalize($key));
    }
}
