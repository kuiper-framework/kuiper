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

namespace kuiper\reflection\cache;

/**
 * Simple LRU (Least Recently Used) cache implementation.
 *
 * Used to limit cache size and prevent unlimited memory growth
 */
class LRUCache
{
    private int $size = 0;

    /**
     * @var array<string, mixed>
     */
    private array $cache = [];

    /**
     * @var array<string, int> Timestamps of key usage
     */
    private array $timestamps = [];

    private int $currentTime = 0;

    public function __construct(
        private readonly int $maxSize = 1000,
        private readonly float $evictionRatio = 0.1,
    ) {
        if ($maxSize <= 0) {
            throw new \InvalidArgumentException('Max size must be greater than 0');
        }
        if ($evictionRatio <= 0 || $evictionRatio >= 1) {
            throw new \InvalidArgumentException('Eviction ratio must be between 0 and 1');
        }
    }

    /**
     * Gets cache value.
     *
     * @param string $key Cache key
     *
     * @return mixed Returns cache value, null if not exists
     */
    public function get(string $key): mixed
    {
        if (!isset($this->cache[$key])) {
            return null;
        }

        // Update access time
        $this->timestamps[$key] = ++$this->currentTime;

        return $this->cache[$key];
    }

    /**
     * Sets cache value.
     *
     * @param string $key   Cache key
     * @param mixed  $value Cache value
     */
    public function set(string $key, mixed $value): void
    {
        // If key exists, update value and timestamp
        if (array_key_exists($key, $this->cache)) {
            $this->cache[$key] = $value;
            $this->timestamps[$key] = ++$this->currentTime;

            return;
        }

        // Check if eviction is needed
        if ($this->size >= $this->maxSize) {
            $this->evict();
        }

        // Add new entry
        $this->cache[$key] = $value;
        $this->timestamps[$key] = ++$this->currentTime;
        ++$this->size;
    }

    /**
     * Checks if the specified key exists in cache.
     */
    public function has(string $key): bool
    {
        return array_key_exists($key, $this->cache);
    }

    /**
     * Clears all cache.
     */
    public function clear(): void
    {
        $this->cache = [];
        $this->timestamps = [];
        $this->size = 0;
        $this->currentTime = 0;
    }

    /**
     * Gets current cache size.
     */
    public function getSize(): int
    {
        return $this->size;
    }

    /**
     * Gets maximum cache size.
     */
    public function getMaxSize(): int
    {
        return $this->maxSize;
    }

    /**
     * Evicts least recently used cache entries.
     */
    private function evict(): void
    {
        // Calculate number of entries to evict
        $evictCount = (int) ceil($this->maxSize * $this->evictionRatio);

        // 按时间戳升序排序后淘汰最旧的若干项。缓存规模 ≤ maxSize（默认 1000），
        // 全排序成本可忽略，此前为此手写的 quickselect 属过度工程。
        asort($this->timestamps);
        foreach (array_slice(array_keys($this->timestamps), 0, $evictCount) as $key) {
            unset($this->cache[$key], $this->timestamps[$key]);
            --$this->size;
        }
    }
}
