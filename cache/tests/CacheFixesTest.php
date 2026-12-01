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

use kuiper\cache\ArrayCache;
use kuiper\cache\ChainedCache;
use kuiper\cache\stash\CacheItemPool;
use kuiper\cache\stash\driver\Ephemeral;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CacheFixesTest extends TestCase
{
    public function testArrayCacheCanStoreNull()
    {
        $cache = new ArrayCache();
        $cache->set('null_key', null);

        // 应该返回 null，而不是 default 值
        $this->assertNull($cache->get('null_key', 'default'));
        $this->assertTrue($cache->has('null_key'));
    }

    public function testArrayCacheCanStoreFalse()
    {
        $cache = new ArrayCache();
        $cache->set('false_key', false);

        // 应该返回 false，而不是 default 值
        $this->assertFalse($cache->get('false_key', 'default'));
        $this->assertTrue($cache->has('false_key'));
    }

    public function testArrayCacheCanStoreZero()
    {
        $cache = new ArrayCache();
        $cache->set('zero_key', 0);

        // 应该返回 0，而不是 default 值
        $this->assertSame(0, $cache->get('zero_key', 'default'));
        $this->assertTrue($cache->has('zero_key'));
    }

    public function testArrayCacheCanStoreEmptyString()
    {
        $cache = new ArrayCache();
        $cache->set('empty_key', '');

        // 应该返回空字符串，而不是 default 值
        $this->assertSame('', $cache->get('empty_key', 'default'));
        $this->assertTrue($cache->has('empty_key'));
    }

    public function testChainedCacheCanStoreNull()
    {
        $cache1 = new ArrayCache();
        $cache2 = new ArrayCache();
        $chainedCache = new ChainedCache([$cache1, $cache2]);

        $chainedCache->set('null_key', null);

        // 应该返回 null，而不是 default 值
        $this->assertNull($chainedCache->get('null_key', 'default'));
        $this->assertTrue($chainedCache->has('null_key'));
    }

    public function testChainedCacheCanStoreFalse()
    {
        $cache1 = new ArrayCache();
        $cache2 = new ArrayCache();
        $chainedCache = new ChainedCache([$cache1, $cache2]);

        $chainedCache->set('false_key', false);

        // 应该返回 false，而不是 default 值
        $this->assertFalse($chainedCache->get('false_key', 'default'));
        $this->assertTrue($chainedCache->has('false_key'));
    }

    public function testChainedCacheCanStoreZero()
    {
        $cache1 = new ArrayCache();
        $cache2 = new ArrayCache();
        $chainedCache = new ChainedCache([$cache1, $cache2]);

        $chainedCache->set('zero_key', 0);

        // 应该返回 0，而不是 default 值
        $this->assertSame(0, $chainedCache->get('zero_key', 'default'));
        $this->assertTrue($chainedCache->has('zero_key'));
    }

    public function testChainedCacheReadFromFirstCache()
    {
        $cache1 = new ArrayCache();
        $cache2 = new ArrayCache();

        // 只在第一个缓存中设置值
        $cache1->set('key', 'value1');

        $chainedCache = new ChainedCache([$cache1, $cache2]);

        // 应该从第一个缓存读取
        $this->assertSame('value1', $chainedCache->get('key'));
    }

    public function testChainedCacheReadFromSecondCache()
    {
        $cache1 = new ArrayCache();
        $cache2 = new ArrayCache();

        // 只在第二个缓存中设置值
        $cache2->set('key', 'value2');

        $chainedCache = new ChainedCache([$cache1, $cache2]);

        // 应该从第二个缓存读取
        $this->assertSame('value2', $chainedCache->get('key'));
    }

    public function testCacheItemPoolLoggingWithLogger()
    {
        $driver = new Ephemeral();
        $pool = new CacheItemPool($driver);

        // 创建一个测试用的 logger
        $testLogger = new class implements LoggerInterface {
            public array $logs = [];

            public function emergency($message, array $context = []): void
            {
                $this->logs[] = ['level' => 'emergency', 'message' => $message, 'context' => $context];
            }

            public function alert($message, array $context = []): void
            {
                $this->logs[] = ['level' => 'alert', 'message' => $message, 'context' => $context];
            }

            public function critical($message, array $context = []): void
            {
                $this->logs[] = ['level' => 'critical', 'message' => $message, 'context' => $context];
            }

            public function error($message, array $context = []): void
            {
                $this->logs[] = ['level' => 'error', 'message' => $message, 'context' => $context];
            }

            public function warning($message, array $context = []): void
            {
                $this->logs[] = ['level' => 'warning', 'message' => $message, 'context' => $context];
            }

            public function notice($message, array $context = []): void
            {
                $this->logs[] = ['level' => 'notice', 'message' => $message, 'context' => $context];
            }

            public function info($message, array $context = []): void
            {
                $this->logs[] = ['level' => 'info', 'message' => $message, 'context' => $context];
            }

            public function debug($message, array $context = []): void
            {
                $this->logs[] = ['level' => 'debug', 'message' => $message, 'context' => $context];
            }

            public function log($level, $message, array $context = []): void
            {
                $this->logs[] = ['level' => $level, 'message' => $message, 'context' => $context];
            }
        };

        $pool->setLogger($testLogger);

        // 执行一些缓存操作
        $item = $pool->getItem('test_key');
        $item->set('test_value');
        $pool->save($item);

        $pool->hasItem('test_key');
        $pool->deleteItem('test_key');
        $pool->clear();

        // 验证日志记录
        $this->assertNotEmpty($testLogger->logs);
        $this->assertTrue(count($testLogger->logs) > 0);

        // 验证有不同级别的日志
        $logLevels = array_unique(array_column($testLogger->logs, 'level'));
        $this->assertContainsEquals('debug', $logLevels);
        $this->assertContainsEquals('info', $logLevels);
        $this->assertContainsEquals('warning', $logLevels);
    }

    public function testCacheItemPoolWorksWithoutLogger()
    {
        $driver = new Ephemeral();
        $pool = new CacheItemPool($driver);

        // 不设置 logger，确保代码仍能正常工作
        $item = $pool->getItem('test_key');
        $item->set('test_value');
        $result = $pool->save($item);

        $this->assertTrue($result);
        $this->assertTrue($pool->hasItem('test_key'));
    }
    /**
     * setMultiple / deleteMultiple 必须传播子调用失败（此前恒 true）.
     */
    public function testChainedCacheSetMultiplePropagatesFailure(): void
    {
        $failing = new class() implements \Psr\SimpleCache\CacheInterface {
            public function get(string $key, mixed $default = null): mixed
            {
                return $default;
            }

            public function set(string $key, mixed $value, int|\DateInterval|null $ttl = null): bool
            {
                return false;
            }

            public function delete(string $key): bool
            {
                return false;
            }

            public function clear(): bool
            {
                return false;
            }

            public function getMultiple(iterable $keys, mixed $default = null): iterable
            {
                return array_fill_keys(is_array($keys) ? $keys : iterator_to_array($keys), $default);
            }

            public function setMultiple(iterable $values, int|\DateInterval|null $ttl = null): bool
            {
                return false;
            }

            public function deleteMultiple(iterable $keys): bool
            {
                return false;
            }

            public function has(string $key): bool
            {
                return false;
            }
        };
        $chained = new ChainedCache([new ArrayCache(), $failing]);

        $this->assertFalse($chained->setMultiple(['a' => 1, 'b' => 2]));
        $this->assertFalse($chained->deleteMultiple(['a', 'b']));
    }
}
