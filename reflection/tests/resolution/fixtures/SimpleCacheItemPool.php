<?php

declare(strict_types=1);

namespace kuiper\reflection\resolution\fixtures;

use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;

class SimpleCacheItemPool implements CacheItemPoolInterface
{
    private array $storage = [];
    private bool $hasData = false;

    public function getItem(string $key): CacheItemInterface
    {
        return new SimpleCacheItem($key, $this->storage[$key] ?? null, isset($this->storage[$key]));
    }

    public function getItems(array $keys = []): iterable
    {
        return [];
    }

    public function hasItem(string $key): bool
    {
        return isset($this->storage[$key]);
    }

    public function clear(): bool
    {
        $this->storage = [];
        $this->hasData = false;

        return true;
    }

    public function deleteItem(string $key): bool
    {
        unset($this->storage[$key]);

        return true;
    }

    public function deleteItems(array $keys): bool
    {
        foreach ($keys as $key) {
            unset($this->storage[$key]);
        }

        return true;
    }

    public function save(CacheItemInterface $item): bool
    {
        $this->storage[$item->getKey()] = $item->get();
        $this->hasData = true;

        return true;
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        return $this->save($item);
    }

    public function commit(): bool
    {
        return true;
    }

    public function hasData(): bool
    {
        return $this->hasData;
    }
}
