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

namespace kuiper\cache\tests\stash\driver;

use kuiper\cache\stash\driver\RedisDriver;
use kuiper\cache\support\FakeRedis;
use PHPUnit\Framework\TestCase;

/**
 * RedisDriver 的键映射 / TTL / group 索引语义.
 *
 * 全部用例基于内存版 \Redis 替身，不需要真实 Redis 服务。
 */
class RedisDriverTest extends TestCase
{
    private FakeRedis $redis;

    protected function setUp(): void
    {
        $this->redis = new FakeRedis();
    }

    public function testRedisOptionIsRequired(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('redis is required');
        new RedisDriver([]);
    }

    public function testRedisOptionMustBeRedisInstance(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('redis option must be an instance of '.\Redis::class);
        new RedisDriver(['redis' => new \stdClass()]);
    }

    public function testStoreAndGetRoundTrip(): void
    {
        $driver = $this->createDriver();
        $expiration = time() + 60;

        $this->assertTrue($driver->storeData('foo', ['v' => 1], $expiration));

        $data = $driver->getData('foo');
        $this->assertSame(['v' => 1], $data['data'] ?? null);
        $this->assertSame($expiration, $data['expiration'] ?? null);
    }

    public function testGetDataReturnsEmptyArrayForMissingKey(): void
    {
        $driver = $this->createDriver();

        $this->assertSame([], $driver->getData('missing'));
    }

    public function testGetDataReturnsEmptyArrayWhenPayloadIsNotAnArray(): void
    {
        $driver = $this->createDriver();
        $this->redis->store[md5(md5('broken'))] = serialize('not-an-array');

        $this->assertSame([], $driver->getData('broken'));
    }

    /**
     * 非 group 键的映射规则：prefix . md5(全部分段 md5 用 '_' 拼接).
     */
    public function testNonGroupKeyIsMappedToPrefixPlusMd5OfFirstSegment(): void
    {
        $driver = $this->createDriver();

        $this->assertTrue($driver->storeData('simple', ['v' => 1], time() + 60));

        $call = $this->redis->lastCall('setex');
        $this->assertNotNull($call);
        $this->assertSame(md5(md5('simple')), $call['key']);
    }

    /**
     * 兼容性：单段键的键名映射保持历史不变（prefix . md5(md5('segment'))），已有缓存不失效.
     */
    public function testSingleSegmentKeyMappingIsUnchanged(): void
    {
        $driver = $this->createDriver(['prefix' => 'app:']);

        $this->assertTrue($driver->storeData('legacy', ['v' => 1], time() + 60));

        $call = $this->redis->lastCall('setex');
        $this->assertNotNull($call);
        $this->assertSame('app:'.md5(md5('legacy')), $call['key']);

        // 单段键写的数据能原样读回（键名未变，历史数据仍然命中）
        $this->redis->store['app:'.md5(md5('legacy'))] = serialize(['data' => ['old' => 'value'], 'expiration' => time() + 60]);
        $this->assertSame(['old' => 'value'], $driver->getData('legacy')['data'] ?? null);
    }

    /**
     * 多段路径键的映射规则：prefix . md5(全部分段的 md5 用 '_' 拼接).
     */
    public function testMultiSegmentKeyIncludesEverySegmentInMapping(): void
    {
        $driver = $this->createDriver();

        $this->assertTrue($driver->storeData('a/b/c', ['v' => 1], time() + 60));

        $call = $this->redis->lastCall('setex');
        $this->assertNotNull($call);
        $this->assertSame(md5(md5('a').'_'.md5('b').'_'.md5('c')), $call['key']);
    }

    public function testPrefixIsPrependedToTheMappedKey(): void
    {
        $driver = $this->createDriver(['prefix' => 'app:']);

        $this->assertTrue($driver->storeData('simple', ['v' => 1], time() + 60));

        $call = $this->redis->lastCall('setex');
        $this->assertNotNull($call);
        $this->assertSame('app:'.md5(md5('simple')), $call['key']);
    }

    public function testNonStringPrefixIsIgnored(): void
    {
        $driver = $this->createDriver(['prefix' => 123]);

        $this->assertTrue($driver->storeData('simple', ['v' => 1], time() + 60));

        $call = $this->redis->lastCall('setex');
        $this->assertNotNull($call);
        $this->assertSame(md5(md5('simple')), $call['key']);
    }

    /**
     * 多段路径键与同首段的一级键必须落到不同的 Redis 键，互不覆盖.
     */
    public function testMultiSegmentKeyDoesNotCollideWithKeySharingTheSameFirstSegment(): void
    {
        $driver = $this->createDriver();

        $this->assertTrue($driver->storeData('a/b/c', ['v' => 'multi'], time() + 60));
        $multiKey = $this->redis->lastCall('setex')['key'] ?? null;

        $this->assertTrue($driver->storeData('a', ['v' => 'single'], time() + 60));
        $singleKey = $this->redis->lastCall('setex')['key'] ?? null;

        $this->assertNotSame($singleKey, $multiKey);
        // 一级键的键名保持历史映射不变
        $this->assertSame(md5(md5('a')), $singleKey);
        // 两者互不覆盖
        $this->assertSame(['v' => 'multi'], $driver->getData('a/b/c')['data'] ?? null);
        $this->assertSame(['v' => 'single'], $driver->getData('a')['data'] ?? null);
    }

    public function testNormalizeKeysHashesEachSegmentAndSkipsEmptyOnes(): void
    {
        $this->assertSame([md5('a'), md5('b')], RedisDriver::normalizeKeys('a/b'));
        $this->assertSame([md5('a'), md5('b')], RedisDriver::normalizeKeys('a//b'));
        $this->assertSame([], RedisDriver::normalizeKeys(''));
    }

    public function testNormalizeKeysKeepsAtMarkerOfTaggedSegment(): void
    {
        // '@' 前缀会被保留，但哈希仍然作用在原始片段（含 '@'）上
        $this->assertSame(['@'.md5('@x'), md5('y')], RedisDriver::normalizeKeys('@x/y'));
    }

    public function testStoreDataSkipsWritingWhenTtlIsBelowOneSecond(): void
    {
        $driver = $this->createDriver();

        // 过期时间已经过去：驱动直接返回成功，但不写入 Redis（避免 TTL<=0 被当成永久）
        $this->assertTrue($driver->storeData('expired', ['v' => 1], time() - 10));

        $this->assertSame([], $this->redis->callsOf('setex'));
        $this->assertSame([], $driver->getData('expired'));
    }

    public function testStoreDataUsesRemainingSecondsAsRedisTtl(): void
    {
        $driver = $this->createDriver();

        $this->assertTrue($driver->storeData('foo', ['v' => 1], time() + 120));

        $call = $this->redis->lastCall('setex');
        $this->assertNotNull($call);
        $this->assertGreaterThanOrEqual(118, $call['ttl']);
        $this->assertLessThanOrEqual(120, $call['ttl']);
    }

    public function testClearDeletesTheItem(): void
    {
        $driver = $this->createDriver();
        $driver->storeData('foo', ['v' => 1], time() + 60);

        $this->assertTrue($driver->clear('foo'));

        $del = $this->redis->lastCall('del');
        $this->assertNotNull($del);
        $this->assertSame(md5(md5('foo')), $del['key']);
        $this->assertSame([], $driver->getData('foo'));
    }

    /**
     * 已知行为：RedisDriver 不支持全量清理，clear() 不带参数时不触碰 Redis.
     */
    public function testClearWithoutKeyDoesNotTouchRedis(): void
    {
        $driver = $this->createDriver();
        $driver->storeData('foo', ['v' => 1], time() + 60);
        $this->redis->calls = [];

        $this->assertTrue($driver->clear());

        $this->assertSame([], $this->redis->calls);
        $this->assertSame(['v' => 1], $driver->getData('foo')['data'] ?? null);
    }

    public function testPurgeIsANoOpBecauseRedisExpiresKeysByItself(): void
    {
        $driver = $this->createDriver();

        $this->assertTrue($driver->purge());
        $this->assertSame([], $this->redis->calls);
    }

    /**
     * group 键使用层级化键：数据键里带上层级的索引版本号.
     */
    public function testGroupKeyUsesHierarchicalKeyWithIndexSuffix(): void
    {
        $driver = $this->createDriver();

        $this->assertTrue($driver->storeData('group.foo', ['v' => 1], time() + 60));

        $call = $this->redis->lastCall('setex');
        $this->assertNotNull($call);
        $this->assertSame(md5('cache:::'.md5('group.foo').'_:::'), $call['key']);
    }

    public function testGroupPrefixIsRequiredToBuildHierarchicalKey(): void
    {
        $driver = $this->createDriver();

        // 不带 group. 前缀的键仍走一级键映射
        $this->assertTrue($driver->storeData('groupfoo', ['v' => 1], time() + 60));

        $call = $this->redis->lastCall('setex');
        $this->assertNotNull($call);
        $this->assertSame(md5(md5('groupfoo')), $call['key']);
    }

    public function testDifferentGroupKeysMapToDifferentRedisKeys(): void
    {
        $driver = $this->createDriver();

        $driver->storeData('group.foo', ['v' => 1], time() + 60);
        $fooKey = $this->redis->lastCall('setex')['key'] ?? null;

        $driver->storeData('group.bar', ['v' => 2], time() + 60);
        $barKey = $this->redis->lastCall('setex')['key'] ?? null;

        $this->assertNotSame($fooKey, $barKey);
    }

    /**
     * group 键失效语义：clear() 会自增层级索引，让该分组下的历史数据整体失效.
     */
    public function testClearGroupKeyIncrementsIndexSoChildrenAreInvalidated(): void
    {
        $driver = $this->createDriver();
        $driver->storeData('group.foo', ['v' => 1], time() + 60);
        $firstKey = $this->redis->lastCall('setex')['key'] ?? null;

        $this->assertTrue($driver->clear('group.foo'));

        $incr = $this->redis->lastCall('incr');
        $this->assertNotNull($incr);
        $this->assertSame(md5(':pathdb::cache:::'.md5('group.foo')), $incr['key']);
        $this->assertSame(1, $this->redis->store[$incr['key']]);

        // 索引变化后旧键不再命中
        $this->assertSame([], $driver->getData('group.foo'));

        // 再次写入时使用新索引生成的新键
        $driver->storeData('group.foo', ['v' => 2], time() + 60);
        $secondKey = $this->redis->lastCall('setex')['key'] ?? null;
        $this->assertNotSame($firstKey, $secondKey);
        $this->assertSame(md5('cache:::'.md5('group.foo').'_1:::'), $secondKey);
    }

    public function testAllowedClassesFalseReplacesObjectsWithIncompleteClass(): void
    {
        $driver = $this->createDriver(['allowed_classes' => false]);
        $object = new \stdClass();
        $object->x = 1;

        $driver->storeData('obj', ['o' => $object], time() + 60);
        $data = $driver->getData('obj');

        $this->assertInstanceOf(\__PHP_Incomplete_Class::class, $data['data']['o'] ?? null);
    }

    public function testAllowedClassesListReplacesOtherObjectsWithIncompleteClass(): void
    {
        $driver = $this->createDriver(['allowed_classes' => [\DateTimeImmutable::class]]);
        $object = new \stdClass();

        $driver->storeData('obj', ['o' => $object], time() + 60);
        $data = $driver->getData('obj');

        $this->assertInstanceOf(\__PHP_Incomplete_Class::class, $data['data']['o'] ?? null);
    }

    public function testPlainPayloadRoundTripsWithRestrictedAllowedClasses(): void
    {
        $driver = $this->createDriver(['allowed_classes' => false]);

        $driver->storeData('plain', ['a' => 1, 'b' => 'x'], time() + 60);

        $this->assertSame(['a' => 1, 'b' => 'x'], $driver->getData('plain')['data'] ?? null);
    }

    /**
     * 需要真实 Redis 服务的用例，默认跳过.
     *
     * 前置条件：环境变量 REDIS_HOST / REDIS_PORT 指向一个可连接的 Redis 实例。
     */
    public function testAgainstRealRedisServer(): void
    {
        $host = getenv('REDIS_HOST');
        if (!is_string($host) || '' === $host) {
            $this->markTestSkipped('需要真实 Redis：设置环境变量 REDIS_HOST（可选 REDIS_PORT）后运行');
        }
        $port = (int) (getenv('REDIS_PORT') ?: 6379);
        $redis = new \Redis();
        try {
            $redis->connect($host, $port, 1.0);
        } catch (\RedisException $e) {
            $this->markTestSkipped('无法连接 Redis '.$host.':'.$port.'：'.$e->getMessage());
        }

        $driver = new RedisDriver(['redis' => $redis]);
        $driver->clear('real-key');
        $this->assertTrue($driver->storeData('real-key', ['v' => 1], time() + 60));
        $this->assertSame(['v' => 1], $driver->getData('real-key')['data'] ?? null);
        $this->assertTrue($driver->clear('real-key'));
        $this->assertSame([], $driver->getData('real-key'));
    }

    /**
     * @param array<string, mixed> $options
     */
    private function createDriver(array $options = []): RedisDriver
    {
        return new RedisDriver(array_merge(['redis' => $this->redis], $options));
    }
}
