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

namespace kuiper\cache\singleflight;

use kuiper\cache\ArrayCache;
use kuiper\cache\support\SingleFlightFakeRedis;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;

/**
 * 单飞（防击穿）行为固化：
 * 占位锁 TTL、超时自回源、崩溃后锁自动过期、释放锁不误删他人锁。
 *
 * 替身 SingleFlightFakeRedis 继承 \Redis，无 redis 扩展时整类 skip（TODO #59）。
 */
#[RequiresPhpExtension('redis')]
class SingleFlightCacheTest extends TestCase
{
    /**
     * 占位锁 TTL 必须覆盖最长等待窗口：max(1, ceil(maxWaitSeconds)) + 1.
     */
    public function testLockIsAcquiredWithTtlCoveringTheWaitWindow(): void
    {
        $redis = new SingleFlightFakeRedis();
        $cache = new ArrayCache();
        $sf = new SingleFlightCache($cache, $redis);

        $value = $sf->getOrCreate('hot/key', static fn (): string => 'value', ttl: 60, maxWaitSeconds: 5.0);

        self::assertSame('value', $value);
        self::assertSame('value', $cache->get('hot/key'));

        $setCalls = $redis->callsOf('set');
        self::assertCount(1, $setCalls);
        $options = $setCalls[0]['options'];
        self::assertArrayHasKey('nx', $options);
        self::assertSame(6, $options['ex'], '占位锁 TTL 应为 ceil(maxWaitSeconds) + 1 = 6 秒');
    }

    /**
     * 命中缓存时既不回源也不加锁.
     */
    public function testCachedValueIsReturnedWithoutProducingOrLocking(): void
    {
        $redis = new SingleFlightFakeRedis();
        $cache = new ArrayCache();
        $cache->set('hot/key', 'cached');
        $sf = new SingleFlightCache($cache, $redis);
        $produced = false;

        $value = $sf->getOrCreate('hot/key', static function () use (&$produced): string {
            $produced = true;

            return 'produced';
        });

        self::assertSame('cached', $value);
        self::assertFalse($produced);
        self::assertSame([], $redis->callsOf('set'));
    }

    /**
     * 没抢到锁时等待持锁进程写好——自己不回源.
     */
    public function testWaitsForTheLockHolderInsteadOfProducing(): void
    {
        $redis = new SingleFlightFakeRedis();
        // 锁已被别的进程持有
        $redis->set('kuiper-cache:sf:'.md5('hot/key'), 'other-token', ['nx', 'ex' => 30]);

        $calls = 0;
        $cache = new class($calls) implements CacheInterface {
            public function __construct(private int &$calls)
            {
            }

            public function get(string $key, mixed $default = null): mixed
            {
                ++$this->calls;

                // 第一次读（getOrCreate 入口）未命中，第二次读（等待轮询）已就绪
                return $this->calls >= 2 ? 'written-by-holder' : $default;
            }

            public function set(string $key, mixed $value, int|\DateInterval|null $ttl = null): bool
            {
                return true;
            }

            public function delete(string $key): bool
            {
                return true;
            }

            public function clear(): bool
            {
                return true;
            }

            public function getMultiple(iterable $keys, mixed $default = null): iterable
            {
                return [];
            }

            public function setMultiple(iterable $values, int|\DateInterval|null $ttl = null): bool
            {
                return true;
            }

            public function deleteMultiple(iterable $keys): bool
            {
                return true;
            }

            public function has(string $key): bool
            {
                return false;
            }
        };

        $sf = new SingleFlightCache($cache, $redis);
        $produced = false;
        $value = $sf->getOrCreate('hot/key', static function () use (&$produced): string {
            $produced = true;

            return 'produced';
        }, maxWaitSeconds: 1.0);

        self::assertSame('written-by-holder', $value);
        self::assertFalse($produced, '等待期间由持锁进程回源，不应自己回源');
    }

    /**
     * 等待超时（持锁进程崩溃但锁还没过期）时自己回源兜底，并记录 warning.
     */
    public function testProducesItselfWhenWaitTimesOut(): void
    {
        $redis = new SingleFlightFakeRedis();
        $redis->set('kuiper-cache:sf:'.md5('hot/key'), 'other-token', ['nx', 'ex' => 30]);
        $cache = new ArrayCache();
        $logs = [];
        $sf = new SingleFlightCache(
            $cache,
            $redis,
            'kuiper-cache:sf:',
            static function (string $level, string $message) use (&$logs): void {
                $logs[] = $level.': '.$message;
            }
        );

        $value = $sf->getOrCreate(
            'hot/key',
            static fn (): string => 'produced-after-timeout',
            maxWaitSeconds: 0.05
        );

        self::assertSame('produced-after-timeout', $value);
        self::assertSame('produced-after-timeout', $cache->get('hot/key'));
        self::assertNotEmpty($logs);
        self::assertStringContainsString('timed out', $logs[0]);
    }

    /**
     * 持锁进程崩溃后锁按 TTL 自动过期，后来者可以重新抢到锁.
     */
    public function testTakesOverAnExpiredLockAfterTheHolderCrashed(): void
    {
        $redis = new SingleFlightFakeRedis();
        // 崩溃的持锁进程留下的锁：TTL 1 秒
        $redis->set('kuiper-cache:sf:'.md5('hot/key'), 'crashed-token', ['nx', 'ex' => 1]);
        $cache = new ArrayCache();
        $sf = new SingleFlightCache($cache, $redis);

        // 锁还没过期：抢不到锁，只能等待
        $produced = 0;
        $sf->getOrCreate('hot/key', static function () use (&$produced): string {
            ++$produced;

            return 'produced';
        }, maxWaitSeconds: 0.05);
        self::assertSame(1, $produced, '锁未过期时应等待超时后自己回源兜底');

        // 锁过期后（模拟持锁进程崩溃）可以重新抢到锁
        $redis->advance(2);
        $cache->delete('hot/key');
        $produced = 0;
        $value = $sf->getOrCreate('hot/key', static function () use (&$produced): string {
            ++$produced;

            return 'produced-after-takeover';
        }, maxWaitSeconds: 0.05);

        self::assertSame('produced-after-takeover', $value);
        self::assertSame(1, $produced);
    }

    /**
     * 释放锁用 Lua 比对 token：锁已被别人接管时不能误删.
     */
    public function testDoesNotReleaseALockTakenOverByAnotherProcess(): void
    {
        $redis = new SingleFlightFakeRedis();
        $cache = new ArrayCache();
        $sf = new SingleFlightCache($cache, $redis);
        $lockKey = 'kuiper-cache:sf:'.md5('hot/key');

        $value = $sf->getOrCreate('hot/key', static function () use ($redis, $lockKey): string {
            // 回源期间锁超时被别人接管
            $redis->store[$lockKey]['value'] = 'another-token';

            return 'produced';
        });

        self::assertSame('produced', $value);
        self::assertTrue($redis->hasKey($lockKey), 'token 不匹配时不得删除他人持有的锁');
    }

    /**
     * 未装 ext-redis（$redis = null）时退化为普通 get→produce→set.
     */
    public function testDegradesToGetProduceSetWithoutRedis(): void
    {
        $cache = new ArrayCache();
        $sf = new SingleFlightCache($cache, null);
        $produced = 0;

        $value = $sf->getOrCreate('hot/key', static function () use (&$produced): string {
            ++$produced;

            return 'produced';
        });

        self::assertSame('produced', $value);
        self::assertSame(1, $produced);
        self::assertSame('produced', $cache->get('hot/key'));
    }

    /**
     * Redis 抖动导致抢锁失败时记录 warning，并最终自己回源（不抛异常）.
     *
     * 抢锁失败按「未抢到锁」处理：先等待持锁者最多 maxWaitSeconds，
     * 超时后自己回源兜底——日志文案必须与此一致（不能写成「直接回源」，
     * 那会让人以为等待窗口被跳过）。
     */
    public function testFallsBackToWaitThenProduceWhenLockAcquisitionFails(): void
    {
        $redis = new SingleFlightFakeRedis();
        $redis->failSet = true;
        $cache = new ArrayCache();
        $logs = [];
        $sf = new SingleFlightCache(
            $cache,
            $redis,
            'kuiper-cache:sf:',
            static function (string $level, string $message) use (&$logs): void {
                $logs[] = $level.': '.$message;
            }
        );

        $value = $sf->getOrCreate(
            'hot/key',
            static fn (): string => 'produced',
            maxWaitSeconds: 0.05
        );

        self::assertSame('produced', $value);
        self::assertNotEmpty($logs);
        self::assertStringContainsString('lock acquisition failed', $logs[0]);
        // 文案要反映真实语义：等待持锁者 → 超时后自己回源
        self::assertStringContainsString('wait-then-produce', $logs[0]);
        self::assertStringNotContainsString('direct produce', $logs[0]);
    }
}
