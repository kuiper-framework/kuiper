<?php

declare(strict_types=1);

namespace kuiper\serializer;

use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;

/**
 * 缓存调用计数装饰器：记录 getItem/save 调用次数，用于断言「缓存命中
 * 语义」（内存缓存拦截持久缓存读取、暖缓存命中后不再重建），防止
 * 读写顺序交换这类行为等价性变异逃逸.
 */
class CountingCachePool implements CacheItemPoolInterface
{
    private int $getItemCalls = 0;

    private int $saveCalls = 0;

    public function __construct(
        private readonly CacheItemPoolInterface $inner
    ) {
    }

    public function getGetItemCalls(): int
    {
        return $this->getItemCalls;
    }

    public function getSaveCalls(): int
    {
        return $this->saveCalls;
    }

    public function getItem(string $key): CacheItemInterface
    {
        ++$this->getItemCalls;

        return $this->inner->getItem($key);
    }

    public function getItems(array $keys = []): array
    {
        return $this->inner->getItems($keys);
    }

    public function hasItem(string $key): bool
    {
        return $this->inner->hasItem($key);
    }

    public function clear(): bool
    {
        return $this->inner->clear();
    }

    public function deleteItem(string $key): bool
    {
        return $this->inner->deleteItem($key);
    }

    public function deleteItems(array $keys): bool
    {
        return $this->inner->deleteItems($keys);
    }

    public function save(CacheItemInterface $item): bool
    {
        ++$this->saveCalls;

        return $this->inner->save($item);
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        return $this->inner->saveDeferred($item);
    }

    public function commit(): bool
    {
        return $this->inner->commit();
    }
}
