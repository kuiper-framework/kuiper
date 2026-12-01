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
use Psr\SimpleCache\CacheInterface;

/**
 * Chains several cache storage together.
 */
class ChainedCache implements CacheInterface
{
    /**
     * @var CacheInterface[]
     */
    private readonly array $cacheList;

    /**
     * ChainedCache constructor.
     *
     * @param iterable<CacheInterface> $cacheList Generator 等一次性 iterable
     *                                            会在构造时固化，避免每个方法
     *                                            重复遍历时空迭代或抛错
     */
    public function __construct(iterable $cacheList)
    {
        $this->cacheList = \is_array($cacheList) ? $cacheList : \iterator_to_array($cacheList);
    }

    /**
     * {@inheritDoc}
     */
    public function get(string $key, mixed $default = null): mixed
    {
        KeyValidator::assertValid($key);

        foreach ($this->cacheList as $cache) {
            if ($cache->has($key)) {
                return $cache->get($key, $default);
            }
        }

        return $default;
    }

    /**
     * {@inheritDoc}
     */
    public function set(string $key, mixed $value, int|\DateInterval|null $ttl = null): bool
    {
        KeyValidator::assertValid($key);

        $ok = true;
        foreach ($this->cacheList as $cache) {
            $ok = $cache->set($key, $value, $ttl) && $ok;
        }

        return $ok;
    }

    /**
     * {@inheritDoc}
     */
    public function delete(string $key): bool
    {
        KeyValidator::assertValid($key);

        $ok = true;
        foreach ($this->cacheList as $cache) {
            $ok = $cache->delete($key) && $ok;
        }

        return $ok;
    }

    /**
     * {@inheritDoc}
     */
    public function clear(): bool
    {
        $ok = true;
        foreach ($this->cacheList as $cache) {
            $ok = $cache->clear() && $ok;
        }

        return $ok;
    }

    /**
     * {@inheritDoc}
     */
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        // 先整体校验所有键：任何一个非法就整体失败，不做部分查询
        $keys = $this->normalizeKeys($keys);

        $values = [];
        foreach ($keys as $key) {
            $values[$key] = $this->get($key, $default);
        }

        return $values;
    }

    /**
     * {@inheritDoc}
     *
     * @param iterable<mixed> $values
     */
    public function setMultiple(iterable $values, int|\DateInterval|null $ttl = null): bool
    {
        // 先整体校验所有键：任何一个非法就整体失败，不写入任何一条
        $normalized = [];
        foreach ($values as $key => $value) {
            if (!is_string($key)) {
                continue;
            }
            KeyValidator::assertValid($key);
            $normalized[$key] = $value;
        }

        foreach ($normalized as $key => $value) {
            $this->set($key, $value, $ttl);
        }

        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function deleteMultiple(iterable $keys): bool
    {
        // 先整体校验所有键：任何一个非法就整体失败，不做部分删除
        $keys = $this->normalizeKeys($keys);

        foreach ($keys as $key) {
            $this->delete($key);
        }

        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function has(string $key): bool
    {
        KeyValidator::assertValid($key);

        foreach ($this->cacheList as $cache) {
            if ($cache->has($key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 校验一组缓存键，全部合法时返回字符串键列表.
     *
     * @param iterable<mixed> $keys
     *
     * @return array<int, string>
     */
    private function normalizeKeys(iterable $keys): array
    {
        $normalized = [];
        foreach ($keys as $key) {
            if (!is_string($key)) {
                throw new InvalidArgumentException(sprintf('Cache key must be string or int, got %s', get_debug_type($key)));
            }
            KeyValidator::assertValid($key);
            $normalized[] = $key;
        }

        return $normalized;
    }
}
