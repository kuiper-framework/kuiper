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

    private int $defaultTtl = self::DEFAULT_TTL;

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

    /**
     * 取缓存条目.
     *
     * PSR-6 要求键非法时抛出 Psr\Cache\InvalidArgumentException；
     * 校验规则与各驱动一致（见 {@see KeyValidator}）.
     *
     * @throws InvalidArgumentException 键为空或不含任何有效分段时抛出
     */
    public function getItem(string $key): CacheItemInterface
    {
        KeyValidator::assertValid($key);

        $this->logDebug('Cache item requested', [
            'key' => $key,
            'method' => 'getItem',
            'default_ttl' => $this->defaultTtl,
        ]);

        $item = new $this->itemClass($key, $this->driver);
        // 条目必须实现包内接口（含 save()），否则 save() 无法持久化该条目；
        // 只查 PSR-6 接口会让不兼容条目到 save() 才暴露
        if (!$item instanceof StashItemInterface) {
            throw new InvalidArgumentException('itemClass must implement '.StashItemInterface::class);
        }

        $item->expiresAfter($this->defaultTtl);

        return $item;
    }

    /**
     * 取多个缓存条目.
     *
     * 全部键先做合法性校验：任一键非法即抛异常，不会返回部分结果.
     *
     * @param array<int, string> $keys
     *
     * @return iterable<mixed>
     *
     * @throws InvalidArgumentException 任一键为空或不含任何有效分段时抛出
     */
    public function getItems(array $keys = []): iterable
    {
        $this->logDebug('Getting multiple cache items', [
            'method' => 'getItems',
            'keys_count' => count($keys),
            'keys' => $keys,
        ]);

        foreach ($keys as $key) {
            KeyValidator::assertValid($key);
        }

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

    /**
     * 缓存条目是否存在.
     *
     * @throws InvalidArgumentException 键为空或不含任何有效分段时抛出
     */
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

    /**
     * 删除缓存条目.
     *
     * @throws InvalidArgumentException 键为空或不含任何有效分段时抛出
     */
    public function deleteItem(string $key): bool
    {
        KeyValidator::assertValid($key);

        $start = microtime(true);

        $this->logInfo('Deleting cache item', [
            'key' => $key,
            'method' => 'deleteItem',
        ]);

        // deleteItem 是精确删除单个条目，不能走 clear($key) 的键树语义
        // （clear 的前缀/子键级联会误删同前缀的兄弟键）
        $result = $this->driver->delete($key);
        $duration = microtime(true) - $start;

        $this->logInfo('Cache item deleted', [
            'key' => $key,
            'success' => $result,
            'duration_ms' => round($duration * 1000, 2),
        ]);

        return $result;
    }

    /**
     * 删除多个缓存条目.
     *
     * 全部键先做合法性校验：任一键非法即抛异常，不会删除任何条目.
     *
     * @param array<int, string> $keys
     *
     * @throws InvalidArgumentException 任一键为空或不含任何有效分段时抛出
     */
    public function deleteItems(array $keys): bool
    {
        $start = microtime(true);
        $count = count($keys);

        $this->logInfo('Deleting multiple cache items', [
            'method' => 'deleteItems',
            'keys_count' => $count,
            'keys' => $keys,
        ]);

        foreach ($keys as $key) {
            KeyValidator::assertValid($key);
        }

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
            if (!$item instanceof StashItemInterface) {
                throw new InvalidArgumentException('Unsupported cache item implementation: '.get_debug_type($item));
            }
            $result = $item->save();
            $duration = microtime(true) - $start;

            $this->logInfo('Cache item saved', [
                'key' => $item->getKey(),
                'success' => $result,
                'duration_ms' => round($duration * 1000, 2),
            ]);

            return $result;
        } catch (\Throwable $e) {
            // 驱动实现可能抛出 Error/TypeError 等 \Exception 之外的异常，
            // 统一记录后重新抛出，避免错误被静默吞掉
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
     * @param string $itemClass 必须是实现了 {@see StashItemInterface} 的已存在类
     *
     * @throws InvalidArgumentException 类不存在或未实现 StashItemInterface 时抛出
     */
    public function setItemClass(string $itemClass): void
    {
        // 校验扩展点的可用性：构造签名不符的问题需在实例化时暴露，
        // 但类不存在/接口不满足可以在注入时就拦截
        if (!class_exists($itemClass) || !is_subclass_of($itemClass, StashItemInterface::class)) {
            throw new InvalidArgumentException(sprintf('itemClass "%s" must be an existing class implementing %s', $itemClass, StashItemInterface::class));
        }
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
