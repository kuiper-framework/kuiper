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

use kuiper\cache\invalidation\LocalInvalidationInterface;
use kuiper\cache\stash\KeyValidator;
use Psr\SimpleCache\CacheInterface;

/**
 * Chains several cache storage together.
 */
class ChainedCache implements CacheInterface, LocalInvalidationInterface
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

        // 哨兵对象用于区分「命中且值等于 default」与「miss」，
        // 避免 has()+get() 双查询（TOCTOU 且多一次底层访问）
        $miss = new \stdClass();
        foreach ($this->cacheList as $cache) {
            $value = $cache->get($key, $miss);
            if ($value !== $miss) {
                return $value;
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
        $keys = KeyValidator::normalizeKeys($keys);

        // 委托各缓存的 getMultiple 批量读取，避免每键全链路 has+get（O(keys×caches)）
        $miss = new \stdClass();
        $values = array_fill_keys($keys, $miss);
        foreach ($this->cacheList as $cache) {
            foreach ($cache->getMultiple($keys, $miss) as $key => $value) {
                if (isset($values[$key]) && $values[$key] === $miss && $value !== $miss) {
                    $values[$key] = $value;
                }
            }
        }

        foreach ($values as $key => $value) {
            if ($value === $miss) {
                $values[$key] = $default;
            }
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
            $normalized[KeyValidator::normalize($key)] = $value;
        }

        // 与 set() 一致聚合各层结果：任何一层失败都要暴露，
        // 不能恒 true（写失败被静默吞掉）
        $ok = true;
        foreach ($normalized as $key => $value) {
            $ok = $this->set($key, $value, $ttl) && $ok;
        }

        return $ok;
    }

    /**
     * {@inheritDoc}
     */
    public function deleteMultiple(iterable $keys): bool
    {
        $keys = KeyValidator::normalizeKeys($keys);

        // 与 delete() 一致聚合各层结果
        $ok = true;
        foreach ($keys as $key) {
            $ok = $this->delete($key) && $ok;
        }

        return $ok;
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
     * 失效本进程内的本地层（跨进程失效广播的本地侧）.
     *
     * 只清理实现 {@see LocalInvalidationInterface} 的层（如 ArrayCache L1、
     * 内嵌的本地 ChainedCache）；包装 Redis 等共享层的实现不实现该接口，
     * 会被跳过——这是刻意设计：失效消息是给「其它进程的本地缓存」的，
     * 共享层数据在本进程 delete 时已删，订阅方再删共享层会造成广播回环
     * 与失效风暴.
     */
    public function invalidateLocal(string $key): void
    {
        KeyValidator::assertValid($key);
        foreach ($this->cacheList as $cache) {
            if ($cache instanceof LocalInvalidationInterface) {
                $cache->invalidateLocal($key);
            }
        }
    }

    /**
     * 清空本进程内的本地层（跨进程失效广播的本地侧），共享层不动.
     */
    public function clearLocal(): void
    {
        foreach ($this->cacheList as $cache) {
            if ($cache instanceof LocalInvalidationInterface) {
                $cache->clearLocal();
            }
        }
    }
}
