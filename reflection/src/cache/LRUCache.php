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
     *
     * Uses selection algorithm to find the $evictCount smallest items
     * without fully sorting all entries.
     */
    private function evict(): void
    {
        // Calculate number of entries to evict
        $evictCount = (int) ceil($this->maxSize * $this->evictionRatio);

        // Build array of [key, timestamp] pairs
        $items = [];
        foreach ($this->timestamps as $key => $timestamp) {
            $items[] = [$key, $timestamp];
        }

        // Partial selection: find $evictCount smallest timestamps
        // This is O(n + k log n) instead of O(n log n)
        $this->partialSelection($items, 0, count($items) - 1, $evictCount);

        // Evict the first $evictCount items (oldest)
        for ($i = 0; $i < $evictCount && $i < count($items); ++$i) {
            $key = $items[$i][0];
            unset($this->cache[$key], $this->timestamps[$key]);
            --$this->size;
        }
    }

    /**
     * Partial selection algorithm (quickselect variant).
     *
     * Partitions array so that first $k elements are the smallest,
     * without fully sorting. Average: O(n), Worst: O(n²)
     *
     * @param array<array{string, int}> $items Array of [key, timestamp] pairs
     * @param int                       $left  Left boundary
     * @param int                       $right Right boundary
     * @param int                       $k     Number of smallest elements to select
     */
    private function partialSelection(array &$items, int $left, int $right, int $k): void
    {
        while ($left < $right) {
            if ($right - $left < 10) {
                // For small arrays, use simple insertion sort
                $this->insertionSort($items, $left, $right);

                return;
            }

            $pivotIndex = $this->partition($items, $left, $right);

            if ($pivotIndex < $k - 1) {
                $left = $pivotIndex + 1;
            } elseif ($pivotIndex > $k - 1) {
                $right = $pivotIndex - 1;
            } else {
                return;
            }
        }
    }

    /**
     * Partitions array around a pivot.
     *
     * @param array<array{string, int}> $items
     *
     * @return int Final pivot position
     */
    private function partition(array &$items, int $left, int $right): int
    {
        // Use median-of-three pivot selection
        $mid = $left + (int) (($right - $left) / 2);

        // Sort left, mid, right to get median
        if ($items[$left][1] > $items[$mid][1]) {
            $this->swap($items, $left, $mid);
        }
        if ($items[$left][1] > $items[$right][1]) {
            $this->swap($items, $left, $right);
        }
        if ($items[$mid][1] > $items[$right][1]) {
            $this->swap($items, $mid, $right);
        }

        // Use mid as pivot
        $this->swap($items, $mid, $right - 1);
        $pivot = $items[$right - 1][1];

        $i = $left;
        $j = $right - 1;

        while (true) {
            while ($items[++$i][1] < $pivot) {
            }
            while ($items[--$j][1] > $pivot) {
            }

            if ($i >= $j) {
                break;
            }

            $this->swap($items, $i, $j);
        }

        $this->swap($items, $i, $right - 1);

        return $i;
    }

    /**
     * Insertion sort for small arrays.
     *
     * @param array<array{string, int}> $items
     */
    private function insertionSort(array &$items, int $left, int $right): void
    {
        for ($i = $left + 1; $i <= $right; ++$i) {
            $key = $items[$i];
            $j = $i - 1;

            while ($j >= $left && $items[$j][1] > $key[1]) {
                $items[$j + 1] = $items[$j];
                --$j;
            }

            $items[$j + 1] = $key;
        }
    }

    /**
     * Swaps two elements in array.
     *
     * @param array<array{string, int}> $items
     */
    private function swap(array &$items, int $i, int $j): void
    {
        $temp = $items[$i];
        $items[$i] = $items[$j];
        $items[$j] = $temp;
    }
}
