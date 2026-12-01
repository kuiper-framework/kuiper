<?php

declare(strict_types=1);

namespace kuiper\integration\cache;

use kuiper\cache\SimpleCache;
use kuiper\cache\stash\CacheItemPool;
use kuiper\cache\stash\driver\Composite;
use kuiper\cache\stash\driver\RedisDriver;
use PHPUnit\Framework\TestCase;

/**
 * RedisDriver 的真实 Redis 集成测试：get/set/删除/TTL/批量/序列化/分组级联失效.
 *
 * 连接走 KUIPER_TEST_REDIS_HOST/_PORT/_AUTH/_DATABASE；连不上自动 skip。
 */
final class RedisDriverIntegrationTest extends TestCase
{
    private \Redis $redis;

    private RedisDriver $driver;

    public static function setUpBeforeClass(): void
    {
        $redis = RedisTestSupport::createRedis();
        if (null === $redis) {
            self::markTestSkipped(RedisTestSupport::skipMessage());
        }
        RedisTestSupport::cleanup($redis);
    }

    protected function setUp(): void
    {
        $redis = RedisTestSupport::createRedis();
        if (null === $redis) {
            $this->markTestSkipped(RedisTestSupport::skipMessage());
        }
        $this->redis = $redis;
        $this->driver = RedisTestSupport::createDriver($redis, ['prefix' => 'kuiper-test-'.$this->name().':']);
    }

    protected function tearDown(): void
    {
        if (isset($this->redis)) {
            RedisTestSupport::cleanup($this->redis, 'kuiper-test-'.$this->name().':');
        }
    }

    public function testStoreAndGetRoundTripWithScalarValues(): void
    {
        $this->driver->storeData('plain', 'hello', time() + 60);
        $data = $this->driver->getData('plain');

        $this->assertSame('hello', $data['data']);
    }

    public function testGetReturnsEmptyForMissingKey(): void
    {
        $this->assertSame([], $this->driver->getData('no-such-key'));
    }

    public function testDeleteRemovesKey(): void
    {
        $this->driver->storeData('gone', 'v', time() + 60);
        $this->assertNotEmpty($this->driver->getData('gone'));

        $this->assertTrue($this->driver->delete('gone'));
        $this->assertSame([], $this->driver->getData('gone'));
        // 删除不存在的键也返回 true（PSR-16 语义）
        $this->assertTrue($this->driver->delete('never-existed'));
    }

    /**
     * 单段普通键的 Redis 键名（makeKeyString 的文档公式：prefix . md5(md5($key))）.
     */
    private function redisKey(string $key): string
    {
        return 'kuiper-test-'.$this->name().':'.md5(md5($key));
    }

    public function testRealTtlExpiration(): void
    {
        // Redis 的 EX 真实倒计时：写入 1 秒 TTL，读回验证，过期后 miss
        $this->driver->storeData('short-lived', 'v1', time() + 1);
        $ttl = $this->redis->ttl($this->redisKey('short-lived'));
        $this->assertGreaterThan(0, $ttl, '写入应带真实 TTL');

        $this->assertNotEmpty($this->driver->getData('short-lived'));
        sleep(2);
        $this->assertSame([], $this->driver->getData('short-lived'), 'TTL 过后应 miss');
    }

    public function testPermanentEntrySurvivesWithoutEx(): void
    {
        // PSR-6 永久条目（PHP_INT_MAX expiration）不能走 SETEX，应写成永久键
        $this->driver->storeData('forever', 'keep', PHP_INT_MAX);
        $this->assertSame(-1, $this->redis->ttl($this->redisKey('forever')));
        $this->assertSame('keep', $this->driver->getData('forever')['data']);
    }

    public function testExpiredExpirationIsRemovedNotStale(): void
    {
        // 过期时间已过的写入必须删掉同键旧值，不能残留可读旧值
        $this->driver->storeData('stale-check', 'old', time() + 60);
        $this->driver->storeData('stale-check', 'new', time() - 1);

        $this->assertSame([], $this->driver->getData('stale-check'));
    }

    public function testNamespacePrefixIsolatesEntries(): void
    {
        $driverA = RedisTestSupport::createDriver($this->redis, ['prefix' => 'kuiper-ns-a:']);
        $driverB = RedisTestSupport::createDriver($this->redis, ['prefix' => 'kuiper-ns-b:']);

        $driverA->storeData('shared-key', 'value-a', time() + 60);

        $this->assertSame('value-a', $driverA->getData('shared-key')['data']);
        $this->assertSame([], $driverB->getData('shared-key'), '不同 namespace 前缀应互相隔离');
    }

    public function testSerializedRoundTripForArraysAndFalsyValues(): void
    {
        $cases = [
            'array' => ['a' => 1, 'nested' => ['b' => [2, 3]]],
            'null' => null,
            'false' => false,
            'zero' => 0,
            'empty-string' => '',
            'unicode' => '中文值 ✨',
            'float' => 1.5,
        ];
        foreach ($cases as $name => $value) {
            $this->driver->storeData('rt-'.$name, $value, time() + 60);
            $data = $this->driver->getData('rt-'.$name);
            $this->assertSame($value, $data['data'] ?? null, "键 $name 的 roundtrip 应保持值不变");
        }
    }

    public function testObjectSerializationRespectsAllowedClasses(): void
    {
        $object = new \DateTimeImmutable('2026-12-02 10:00:00');

        // 默认 allowed_classes=false：对象按 miss 处理（防 PHP 对象注入）
        $strictDriver = RedisTestSupport::createDriver($this->redis, ['prefix' => 'kuiper-strict:']);
        $strictDriver->storeData('obj', $object, time() + 60);
        $this->assertSame([], $strictDriver->getData('obj'), '白名单外对象应按 miss 处理');

        // 白名单放行后可完整读回
        $allowDriver = RedisTestSupport::createDriver($this->redis, [
            'prefix' => 'kuiper-allow:',
            'allowed_classes' => [\DateTimeImmutable::class],
        ]);
        $allowDriver->storeData('obj', $object, time() + 60);
        $restored = $allowDriver->getData('obj')['data'] ?? null;
        $this->assertInstanceOf(\DateTimeImmutable::class, $restored);
        $this->assertSame('2026-12-02T10:00:00+00:00', $restored->format(DATE_ATOM));
    }

    public function testGroupCascadeInvalidation(): void
    {
        // 分组键（group. 前缀）clear 后，同组子键应级联失效
        $pool = new CacheItemPool($this->driver);
        $item = $pool->getItem('group.users/alice');
        $item->set('alice-v1');
        $this->assertTrue($pool->save($item));

        $hit = $pool->getItem('group.users/alice');
        $this->assertTrue($hit->isHit());
        $this->assertSame('alice-v1', $hit->get());

        // 组级失效：整组不可读
        $this->assertTrue($this->driver->clear('group.users'));
        $this->assertFalse($pool->getItem('group.users/alice')->isHit(), '组 clear 后子键应失效');

        // 失效后写入新值立即可见
        $fresh = $pool->getItem('group.users/alice');
        $fresh->set('alice-v2');
        $pool->save($fresh);
        $this->assertSame('alice-v2', $pool->getItem('group.users/alice')->get());
    }

    public function testClearAllRemovesDriverScopedKeys(): void
    {
        $this->driver->storeData('wipe-1', 'v', time() + 60);
        $this->driver->storeData('wipe-2', 'v', time() + 60);
        $pool = new CacheItemPool($this->driver);
        $item = $pool->getItem('group.g/w1');
        $item->set('v');
        $pool->save($item);

        $this->assertTrue($this->driver->clear());
        $this->assertSame([], $this->driver->getData('wipe-1'));
        $this->assertSame([], $this->driver->getData('wipe-2'));
        $this->assertFalse($pool->getItem('group.g/w1')->isHit());
    }

    public function testSimpleCachePsrsixFacade(): void
    {
        $pool = new CacheItemPool($this->driver);
        $pool->setDefaultTtl(60);
        $cache = new SimpleCache($pool);

        $this->assertTrue($cache->set('facade/key', ['v' => 1]));
        $this->assertSame(['v' => 1], $cache->get('facade/key'));
        $this->assertTrue($cache->has('facade/key'));

        $this->assertSame(['v' => 1], $cache->getMultiple(['facade/key', 'facade/missing'], 'dft')['facade/key']);
        $this->assertSame('dft', $cache->getMultiple(['facade/missing'], 'dft')['facade/missing']);

        $this->assertTrue($cache->delete('facade/key'));
        $this->assertFalse($cache->has('facade/key'));

        // falsy 值不被误判为 miss
        $cache->set('facade/null', null);
        $cache->set('facade/false', false);
        $this->assertTrue($cache->has('facade/null'));
        $this->assertNull($cache->get('facade/null'));
        $this->assertTrue($cache->has('facade/false'));
        $this->assertFalse($cache->get('facade/false'));
    }

    public function testCompositeWriteThroughAndBackfillWithRealRedis(): void
    {
        // L1 内存 + L2 Redis：写穿全层、L1 miss 从 L2 回填
        $ephemeral = new \kuiper\cache\stash\driver\Ephemeral();
        $redisDriver = RedisTestSupport::createDriver($this->redis, ['prefix' => 'kuiper-comp:']);
        $composite = new Composite(['drivers' => [$ephemeral, $redisDriver]]);

        $pool = new CacheItemPool($composite);
        $pool->setDefaultTtl(60);

        $item = $pool->getItem('backfill/key');
        $item->set('through-v1');
        $pool->save($item);

        // 写穿：两层都能读到
        $this->assertNotEmpty($ephemeral->getData('backfill/key'), 'L1 应有数据（写穿）');
        $this->assertNotEmpty($redisDriver->getData('backfill/key'), 'L2 应有数据（写穿）');

        // L1 数据被清（模拟重启/过期）后从 L2 回填
        $ephemeral->clear();
        $this->assertSame([], $ephemeral->getData('backfill/key'));
        $this->assertSame('through-v1', $pool->getItem('backfill/key')->get(), 'L1 miss 应从 L2 回填');
        $this->assertNotEmpty($ephemeral->getData('backfill/key'), '回填后 L1 应有数据');
    }

    public function testCompositeDeleteInvalidatesAllLayers(): void
    {
        $ephemeral = new \kuiper\cache\stash\driver\Ephemeral();
        $redisDriver = RedisTestSupport::createDriver($this->redis, ['prefix' => 'kuiper-comp:']);
        $composite = new Composite(['drivers' => [$ephemeral, $redisDriver]]);

        $composite->storeData('del/key', 'v', time() + 60);
        $this->assertNotEmpty($composite->getData('del/key'));

        $composite->delete('del/key');
        $this->assertSame([], $ephemeral->getData('del/key'), 'delete 应覆盖 L1');
        $this->assertSame([], $redisDriver->getData('del/key'), 'delete 应覆盖 L2');
        $this->assertSame([], $composite->getData('del/key'));
    }
}
