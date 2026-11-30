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

namespace kuiper\cache\stash;

use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;

/**
 * PSR-6 Cache implementation borrows from [Stash](https://github.com/tedious/Stash).
 */
class CacheItemPool implements CacheItemPoolInterface, LoggerAwareInterface, CacheConstants
{
    use LoggerAwareTrait;

    private string $itemClass = CacheItem::class;

    private int $defaultTtl = 300;

    private DriverInterface $driver;

    /**
     * @var CacheItemInterface[]
     */
    private array $deferredItems = [];

    /**
     * @param DriverInterface $driver
     */
    public function __construct(DriverInterface $driver)
    {
        $this->driver = $driver;
    }

    public function getItem(string $key): CacheItemInterface
    {
        $this->logDebug('Cache item requested', [
            'key' => $key,
            'method' => 'getItem',
            'default_ttl' => $this->defaultTtl,
        ]);

        $item = new $this->itemClass($key, $this->driver);
        if (!$item instanceof CacheItemInterface) {
            throw new \InvalidArgumentException('itemClass must implement '.CacheItemInterface::class);
        }

        $item->expiresAfter($this->defaultTtl);

        return $item;
    }

    /**
     * @return iterable<mixed>
     */
    public function getItems(array $keys = []): iterable
    {
        $this->logDebug('Getting multiple cache items', [
            'method' => 'getItems',
            'keys_count' => count($keys),
            'keys' => $keys,
        ]);

        $items = [];
        foreach ($keys as $key) {
            $item = $this->getItem($key);
            $items[$item->getKey()] = $item;
        }

        $this->logDebug('Multiple cache items retrieved', [
            'method' => 'getItems',
            'items_count' => count($items),
        ]);

        return new \ArrayIterator($items);
    }

    public function hasItem(string $key): bool
    {
        $start = microtime(true);

        $this->logDebug('Checking cache item existence', [
            'key' => $key,
            'method' => 'hasItem',
        ]);

        $result = $this->getItem($key)->isHit();
        $duration = microtime(true) - $start;

        $this->logDebug('Cache item existence checked', [
            'key' => $key,
            'exists' => $result,
            'duration_ms' => round($duration * 1000, 2),
        ]);

        return $result;
    }

    public function clear(): bool
    {
        $start = microtime(true);

        $this->logWarning('Clearing cache pool', [
            'method' => 'clear',
            'deferred_items_count' => count($this->deferredItems),
        ]);

        $result = $this->driver->clear();
        $duration = microtime(true) - $start;

        $this->logWarning('Cache pool cleared', [
            'success' => $result,
            'duration_ms' => round($duration * 1000, 2),
        ]);

        return $result;
    }

    public function deleteItem(string $key): bool
    {
        $start = microtime(true);

        $this->logInfo('Deleting cache item', [
            'key' => $key,
            'method' => 'deleteItem',
        ]);

        $result = $this->driver->clear($key);
        $duration = microtime(true) - $start;

        $this->logInfo('Cache item deleted', [
            'key' => $key,
            'success' => $result,
            'duration_ms' => round($duration * 1000, 2),
        ]);

        return $result;
    }

    public function deleteItems(array $keys): bool
    {
        $start = microtime(true);
        $count = count($keys);

        $this->logInfo('Deleting multiple cache items', [
            'method' => 'deleteItems',
            'keys_count' => $count,
            'keys' => $keys,
        ]);

        $results = true;
        foreach ($keys as $key) {
            $results = $this->deleteItem($key) && $results;
        }

        $duration = microtime(true) - $start;

        $this->logInfo('Multiple cache items deleted', [
            'success' => $results,
            'count' => $count,
            'duration_ms' => round($duration * 1000, 2),
        ]);

        return $results;
    }

    public function save(CacheItemInterface $item): bool
    {
        $start = microtime(true);

        $this->logInfo('Saving cache item', [
            'key' => $item->getKey(),
            'method' => 'save',
        ]);

        try {
            if (!$item instanceof CacheItem) {
                throw new \InvalidArgumentException('Unsupported cache item implementation: '.get_debug_type($item));
            }
            $result = $item->save();
            $duration = microtime(true) - $start;

            $this->logInfo('Cache item saved', [
                'key' => $item->getKey(),
                'success' => $result,
                'duration_ms' => round($duration * 1000, 2),
            ]);

            return $result;
        } catch (\Exception $e) {
            $this->logError('Failed to save cache item', [
                'key' => $item->getKey(),
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            throw $e;
        }
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        $this->logDebug('Deferring cache item', [
            'key' => $item->getKey(),
            'method' => 'saveDeferred',
            'deferred_count' => count($this->deferredItems) + 1,
        ]);

        $this->deferredItems[] = $item;

        return true;
    }

    public function commit(): bool
    {
        if (empty($this->deferredItems)) {
            $this->logDebug('Cache commit: no deferred items');

            return true;
        }

        $start = microtime(true);
        $count = count($this->deferredItems);

        $this->logInfo('Committing deferred cache items', [
            'method' => 'commit',
            'deferred_count' => $count,
        ]);

        $success = true;
        foreach ($this->deferredItems as $item) {
            $success = $this->save($item) && $success;
        }

        $this->deferredItems = [];
        $duration = microtime(true) - $start;

        $this->logInfo('Deferred cache items committed', [
            'success' => $success,
            'count' => $count,
            'duration_ms' => round($duration * 1000, 2),
        ]);

        return $success;
    }

    /**
     * @return string
     */
    public function getItemClass(): string
    {
        return $this->itemClass;
    }

    /**
     * @param string $itemClass
     */
    public function setItemClass(string $itemClass): void
    {
        $this->itemClass = $itemClass;
    }

    /**
     * @return int
     */
    public function getDefaultTtl(): int
    {
        return $this->defaultTtl;
    }

    /**
     * @param int $defaultTtl
     */
    public function setDefaultTtl(int $defaultTtl): void
    {
        $this->defaultTtl = $defaultTtl;
    }

    /**
     * Log debug message if logger is available.
     *
     * @param array<mixed> $context
     */
    private function logDebug(string $message, array $context = []): void
    {
        if ($this->logger) {
            $this->logger->debug($message, $context);
        }
    }

    /**
     * Log info message if logger is available.
     *
     * @param array<mixed> $context
     */
    private function logInfo(string $message, array $context = []): void
    {
        if ($this->logger) {
            $this->logger->info($message, $context);
        }
    }

    /**
     * Log warning message if logger is available.
     *
     * @param array<mixed> $context
     */
    private function logWarning(string $message, array $context = []): void
    {
        if ($this->logger) {
            $this->logger->warning($message, $context);
        }
    }

    /**
     * Log error message if logger is available.
     *
     * @param array<mixed> $context
     */
    private function logError(string $message, array $context = []): void
    {
        if ($this->logger) {
            $this->logger->error($message, $context);
        }
    }
}
