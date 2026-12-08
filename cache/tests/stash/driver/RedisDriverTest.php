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
use kuiper\cache\support\RecordingLogger;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * 通配白名单 fixture：宿主类（含私有属性）与嵌套子对象.
 */
class WildcardDtoProfile
{
    public object $avatar;

    private string $token = 'tkn';
}

class WildcardDtoAvatar
{
    public string $url = 'https://example.test/a.png';
}

/**
 * 对抗性 payload 探针：藏在字符串值里的伪对象头不应被实例化，
 * 用 __wakeup 计数证明.
 */
class WildcardPayloadProbe
{
    public static int $wakeupCount = 0;

    public function __wakeup(): void
    {
        ++self::$wakeupCount;
    }
}

/**
 * 嵌套 fixture：白名单内的宿主类里嵌着白名单外的对象.
 */
class NestedIncompleteHost
{
    /** @var object|null public 属性里的嵌套对象 */
    public $inner;

    /** @var object|null private 属性里的嵌套对象 */
    private $secretInner;

    /**
     * @param object|null $inner       public 属性里的嵌套对象
     * @param object|null $secretInner private 属性里的嵌套对象
     */
    public function __construct(?object $inner = null, ?object $secretInner = null)
    {
        $this->inner = $inner;
        $this->secretInner = $secretInner;
    }
}

/**
 * 白名单外的被嵌套对象.
 */
class NestedIncompleteInner
{
    public string $name = 'inner';
}

/**
 * RedisDriver 的键映射 / TTL / group 索引语义.
 *
 * 全部用例基于内存版 \Redis 替身，不需要真实 Redis 服务；
 * 但替身 FakeRedis 继承 \Redis，无 redis 扩展时整类 skip（无扩展形态必须绿，TODO #59）。
 */
#[RequiresPhpExtension('redis')]
class RedisDriverTest extends TestCase
{
    private const FIXTURE_NS = 'kuiper\cache\tests\stash\driver\\';

    private FakeRedis $redis;

    protected function setUp(): void
    {
        $this->redis = new FakeRedis();
        WildcardPayloadProbe::$wakeupCount = 0;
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

    /**
     * 普通键映射：docblock 中记载的示例必须与实现一致（防止注释再次漂移）.
     */
    public function testDocumentedKeyMappingMatchesImplementation(): void
    {
        $driver = $this->createDriver(['prefix' => 'app:']);
        $makeKeyString = new \ReflectionMethod($driver, 'makeKeyString');
        $makeKeyString->setAccessible(true);

        // - makeKeyString('simple')      → prefix . md5(md5('simple'))
        $this->assertSame(
            'app:'.md5(md5('simple')),
            $makeKeyString->invoke($driver, 'simple')
        );

        // - makeKeyString('path/to/key') → prefix . md5(md5('path')_md5('to')_md5('key'))
        $this->assertSame(
            'app:'.md5(md5('path').'_'.md5('to').'_'.md5('key')),
            $makeKeyString->invoke($driver, 'path/to/key')
        );

        // - makeKeyString('group.foo')      → prefix . md5('cache:::' . md5('group.foo') . '_:::')
        // - makeKeyString('group.foo', true) → prefix . md5(':pathdb::cache:::' . md5('group.foo'))
        $this->assertSame(
            'app:'.md5('cache:::'.md5('group.foo').'_:::'),
            $makeKeyString->invoke($driver, 'group.foo')
        );
        $this->assertSame(
            'app:'.md5(':pathdb::cache:::'.md5('group.foo')),
            $makeKeyString->invoke($driver, 'group.foo', true)
        );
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

    /**
     * 过期时间已经过去的条目不应留在缓存中：不能以 <=0 的 TTL 写入 Redis
     * （会被当成永久键），也不能只跳过写入 —— 同键上的旧值必须一并清掉，
     * 否则旧值仍会被读到（陈旧命中）.
     */
    public function testExpiredItemIsRemovedInsteadOfStored(): void
    {
        $driver = $this->createDriver();

        // 过期时间已经过去：写入被解释为「立即失效」，同键旧值一并删除
        $this->assertTrue($driver->storeData('expired', ['v' => 1], time() - 10));

        $del = $this->redis->lastCall('del');
        $this->assertNotNull($del);
        $this->assertSame(md5(md5('expired')), $del['key']);
        $this->assertSame([], $this->redis->callsOf('setex'));
        $this->assertSame([], $driver->getData('expired'));
    }

    /**
     * 对已有有效值的键写入一个已过期的条目时，旧值必须一并失效.
     */
    public function testExpiredWriteInvalidatesThePreviouslyStoredValue(): void
    {
        $driver = $this->createDriver();
        $driver->storeData('k', ['v' => 'old'], time() + 300);
        $this->assertSame(['v' => 'old'], $driver->getData('k')['data'] ?? null);

        $this->assertTrue($driver->storeData('k', ['v' => 'new'], time() - 1));

        $this->assertSame([], $driver->getData('k'));
        $this->assertArrayNotHasKey(md5(md5('k')), $this->redis->store);
    }

    /**
     * 键合法性：空键（或只含分隔符、没有任何有效分段的键）必须抛出
     * PSR-6 要求的 InvalidArgumentException，而不是被静默映射成 md5('').
     */
    public function testEmptyKeyIsRejected(): void
    {
        $driver = $this->createDriver();

        $this->expectException(\Psr\Cache\InvalidArgumentException::class);
        $this->expectExceptionMessage('must contain at least one non-empty segment');
        $driver->getData('');
    }

    public function testEmptyKeyIsRejectedForStoreData(): void
    {
        $driver = $this->createDriver();

        $this->expectException(\Psr\Cache\InvalidArgumentException::class);
        $driver->storeData('', ['v' => 1], time() + 60);
    }

    public function testEmptyKeyIsRejectedForClear(): void
    {
        $driver = $this->createDriver();

        $this->expectException(\Psr\Cache\InvalidArgumentException::class);
        $driver->clear('');
    }

    public function testSlashOnlyKeyIsRejected(): void
    {
        $driver = $this->createDriver();

        $this->expectException(\Psr\Cache\InvalidArgumentException::class);
        $driver->getData('///');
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
     * PSR-6 的 clear() 应清空整个池：所有本驱动写出的键（含分组索引键）都要删除.
     */
    public function testClearWithoutKeyRemovesEveryDriverKey(): void
    {
        $driver = $this->createDriver();
        $driver->storeData('foo', ['v' => 1], time() + 60);
        $driver->storeData('bar/baz', ['v' => 2], time() + 60);
        $driver->storeData('group.foo', ['v' => 3], time() + 60);
        // clear('group.foo') 会自增索引，落一个索引键（它也属于本驱动的键）
        $driver->clear('group.foo');
        $groupIndexKey = md5(':pathdb::cache:::'.md5('group.foo'));
        $this->assertArrayHasKey($groupIndexKey, $this->redis->store);

        $this->assertTrue($driver->clear());

        $this->assertSame([], $driver->getData('foo'));
        $this->assertSame([], $driver->getData('bar/baz'));
        $this->assertSame([], $driver->getData('group.foo'));
        // 分组索引键也必须删除，否则整组数据不会失效
        $this->assertArrayNotHasKey($groupIndexKey, $this->redis->store);
    }

    /**
     * clear() 只清理本驱动写出的键：同库中其它前缀 / 其它形态的键不受影响.
     */
    public function testClearWithoutKeyKeepsForeignKeys(): void
    {
        $driver = $this->createDriver(['prefix' => 'app:']);
        $driver->storeData('foo', ['v' => 1], time() + 60);

        // 其它前缀的键，以及本前缀下形态不匹配的键，都不属于本驱动
        $this->redis->store['other:'.md5('x')] = 'keep';
        $this->redis->store['app:not-md5-shaped'] = 'keep';

        $this->assertTrue($driver->clear());

        $this->assertSame([], $driver->getData('foo'));
        $this->assertSame('keep', $this->redis->store['other:'.md5('x')]);
        $this->assertSame('keep', $this->redis->store['app:not-md5-shaped']);
    }

    /**
     * clear() 之后分组键重新写入时使用新的索引版本（旧数据不会被复用）.
     */
    public function testClearResetsTheGroupIndex(): void
    {
        $driver = $this->createDriver();
        $driver->storeData('group.foo', ['v' => 1], time() + 60);
        $firstKey = $this->redis->lastCall('setex')['key'] ?? null;

        $driver->clear();
        $driver->storeData('group.foo', ['v' => 2], time() + 60);
        $secondKey = $this->redis->lastCall('setex')['key'] ?? null;

        $this->assertSame($firstKey, $secondKey);
        $this->assertSame(['v' => 2], $driver->getData('group.foo')['data'] ?? null);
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

    /**
     * 分组索引版本号的本地缓存：默认 TTL 1 秒，读路径第二次不再直读索引键；
     * index_cache_ttl = 0 时禁用本地缓存，每次读都直读索引键.
     */
    public function testIndexCacheTtlZeroDisablesTheLocalIndexCache(): void
    {
        // 默认（index_cache_ttl = 1）：索引版本号走本地缓存
        $redis = new FakeRedis();
        $driver = new RedisDriver(['redis' => $redis]);
        $driver->storeData('group.foo/1', ['v' => 1], time() + 60);

        $driver->getData('group.foo/1');
        $afterFirstRead = count($redis->callsOf('get'));
        $driver->getData('group.foo/1');
        $afterSecondRead = count($redis->callsOf('get'));

        // 第二次读只访问数据键（索引版本号命中本地缓存）
        $this->assertSame($afterFirstRead + 1, $afterSecondRead);

        // index_cache_ttl = 0：禁用本地缓存，每次读都直读两层索引键 + 数据键
        $redis = new FakeRedis();
        $driver = new RedisDriver(['redis' => $redis, 'index_cache_ttl' => 0]);
        $driver->storeData('group.foo/1', ['v' => 1], time() + 60);

        $driver->getData('group.foo/1');
        $afterFirstRead = count($redis->callsOf('get'));
        $driver->getData('group.foo/1');
        $afterSecondRead = count($redis->callsOf('get'));

        $this->assertSame($afterFirstRead + 3, $afterSecondRead, '每次读都要重新访问两层索引键与数据键');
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

    /**
     * allowed_classes=false 时对象会被反序列化为 __PHP_Incomplete_Class：
     * 该值对业务不可用，读取必须按 miss 处理（并记录告警），而不是把哑对象返回.
     */
    public function testAllowedClassesFalseTreatsObjectEntryAsMiss(): void
    {
        $logger = new RecordingLogger();
        $driver = $this->createDriver(['allowed_classes' => false]);
        $driver->setLogger($logger);
        $object = new \stdClass();
        $object->x = 1;

        $driver->storeData('obj', ['o' => $object], time() + 60);
        $data = $driver->getData('obj');

        $this->assertSame([], $data);
        $this->assertTrue($logger->hasRecord('warning', '__PHP_Incomplete_Class'));
    }

    /**
     * 白名单外的类同样退化为 __PHP_Incomplete_Class → 按 miss 处理.
     */
    public function testAllowedClassesListTreatsOtherObjectsAsMiss(): void
    {
        $driver = $this->createDriver(['allowed_classes' => [\DateTimeImmutable::class]]);
        $object = new \stdClass();

        $driver->storeData('obj', ['o' => $object], time() + 60);
        $data = $driver->getData('obj');

        $this->assertSame([], $data);
    }

    /**
     * 白名单内的宿主对象里嵌套白名单外的对象：检测必须深入任意对象的
     * 属性（含 private 属性），整条按 miss 处理、记录告警并删除损坏条目.
     */
    public function testNestedIncompleteClassInsideWhitelistedObjectIsMissAndEntryDeleted(): void
    {
        $logger = new RecordingLogger();
        $driver = $this->createDriver(['allowed_classes' => [NestedIncompleteHost::class]]);
        $driver->setLogger($logger);
        $host = new NestedIncompleteHost(new NestedIncompleteInner(), new NestedIncompleteInner());

        $driver->storeData('nested', ['host' => $host], time() + 60);
        $this->assertCount(1, $this->redis->store);

        $data = $driver->getData('nested');

        $this->assertSame([], $data, '嵌套在宿主对象里的白名单外对象 → miss');
        $this->assertTrue($logger->hasRecord('warning', '__PHP_Incomplete_Class'));
        $this->assertSame([], $this->redis->store, '损坏条目应被删除');
    }

    /**
     * 白名单内的类正常还原，不受 Incomplete-Class 检测影响.
     */
    public function testAllowedClassesListRestoresWhitelistedClass(): void
    {
        $driver = $this->createDriver(['allowed_classes' => [\DateTimeImmutable::class]]);
        $date = new \DateTimeImmutable('2026-01-01 00:00:00');

        $driver->storeData('date', ['d' => $date], time() + 60);
        $data = $driver->getData('date');

        $this->assertInstanceOf(\DateTimeImmutable::class, $data['data']['d'] ?? null);
    }

    public function testPlainPayloadRoundTripsWithRestrictedAllowedClasses(): void
    {
        $driver = $this->createDriver(['allowed_classes' => false]);

        $driver->storeData('plain', ['a' => 1, 'b' => 'x'], time() + 60);

        $this->assertSame(['a' => 1, 'b' => 'x'], $driver->getData('plain')['data'] ?? null);
    }

    /**
     * 通配命名空间前缀命中（含嵌套子对象与宿主类私有属性）→ 正常反序列化.
     */
    public function testWildcardAllowedClassesRestoreNestedObjects(): void
    {
        $driver = $this->createDriver(['allowed_classes' => [self::FIXTURE_NS.'WildcardDto*']]);
        $profile = new WildcardDtoProfile();
        $profile->avatar = new WildcardDtoAvatar();

        $driver->storeData('profile', ['p' => $profile], time() + 60);
        $data = $driver->getData('profile');

        $restored = $data['data']['p'] ?? null;
        $this->assertInstanceOf(WildcardDtoProfile::class, $restored);
        $this->assertInstanceOf(WildcardDtoAvatar::class, $restored->avatar);
        $token = new \ReflectionProperty(WildcardDtoProfile::class, 'token');
        $this->assertSame('tkn', $token->getValue($restored));
    }

    /**
     * 通配不命中 → __PHP_Incomplete_Class → miss + warning（兜底行为不回归）.
     */
    public function testUnmatchedWildcardTreatsObjectEntryAsMissWithWarning(): void
    {
        $logger = new RecordingLogger();
        $driver = $this->createDriver(['allowed_classes' => ['Other\Namespace\*']]);
        $driver->setLogger($logger);

        $driver->storeData('obj', ['o' => new WildcardDtoProfile()], time() + 60);

        $this->assertSame([], $driver->getData('obj'));
        $this->assertTrue($logger->hasRecord('warning', '__PHP_Incomplete_Class'));
    }

    /**
     * 精确 + 通配混用：精确条目放行自身，通配条目放行命名空间内的类.
     */
    public function testWildcardAndExactAllowedClassesCanBeMixed(): void
    {
        $driver = $this->createDriver(['allowed_classes' => [\DateTimeImmutable::class, self::FIXTURE_NS.'WildcardDto*']]);
        $now = new \DateTimeImmutable('2026-06-01 12:00:00');
        $profile = new WildcardDtoProfile();
        $profile->avatar = new WildcardDtoAvatar();

        $driver->storeData('mixed', ['when' => $now, 'p' => $profile], time() + 60);
        $data = $driver->getData('mixed');

        $this->assertInstanceOf(\DateTimeImmutable::class, $data['data']['when'] ?? null);
        $this->assertInstanceOf(WildcardDtoProfile::class, $data['data']['p'] ?? null);
        $this->assertInstanceOf(WildcardDtoAvatar::class, $data['data']['p']->avatar ?? null);
    }

    /**
     * map 写法的通配条目（['Foo\*' => true]）与 list 写法等效.
     */
    public function testMapStyleWildcardOptionIsAccepted(): void
    {
        $driver = $this->createDriver(['allowed_classes' => [self::FIXTURE_NS.'WildcardDto*' => true]]);

        $driver->storeData('map', ['a' => new WildcardDtoAvatar()], time() + 60);

        $this->assertInstanceOf(WildcardDtoAvatar::class, $driver->getData('map')['data']['a'] ?? null);
    }

    /**
     * 裸 "*" 等于放行一切类：配置必须在构造时失败（fail-fast），
     * 而不是每次读取时被异常兜底吞成 miss（用户无从发现配置写错）.
     */
    public function testBareWildcardOptionIsRejectedAtConstruction(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('allowed_classes=true');

        new RedisDriver(['redis' => $this->redis, 'allowed_classes' => ['*']]);
    }

    /**
     * 对抗性 payload：长度正确的伪对象头藏在字符串值里——即使通配模式
     * 把它多列入白名单（无害），读取后它仍是字符串、从未被实例化.
     */
    public function testObjectHeaderInsideStringValueIsNotInstantiated(): void
    {
        $driver = $this->createDriver(['allowed_classes' => [self::FIXTURE_NS.'WildcardPayload*']]);
        $fakeHeader = sprintf('O:%d:"%s":1:{s:1:"a";i:1;}', strlen(WildcardPayloadProbe::class), WildcardPayloadProbe::class);

        $driver->storeData('adversarial', ['x' => $fakeHeader], time() + 60);
        $data = $driver->getData('adversarial');

        $this->assertSame($fakeHeader, $data['data']['x'] ?? null);
        $this->assertSame(0, WildcardPayloadProbe::$wakeupCount);
    }

    /**
     * 永久条目（expiresAfter(null) → expiration = PHP_INT_MAX）不能走 SETEX：
     * Redis 的 EX 用 int32 承载，超大 TTL 服务端报 invalid expire time，
     * 写入直接失败、读回为空。必须改用不带 EX 的 SET，且读取能命中.
     */
    public function testPermanentEntryIsStoredWithoutExpiry(): void
    {
        $driver = $this->createDriver();

        $this->assertTrue($driver->storeData('forever', ['v' => 1], PHP_INT_MAX));

        // 不应再调用 setex
        $this->assertSame([], $this->redis->callsOf('setex'));
        // 走不带 EX 的 set
        $set = $this->redis->lastCall('set');
        $this->assertNotNull($set);
        $this->assertSame(md5(md5('forever')), $set['key']);

        // 条目可读回（expiration 保持 PHP_INT_MAX，不会过期）
        $data = $driver->getData('forever');
        $this->assertSame(['v' => 1], $data['data'] ?? null);
        $this->assertSame(PHP_INT_MAX, $data['expiration'] ?? null);
    }

    /**
     * 写失败必须返回 false 并记录告警（此前静默吞掉，缓存丢失无从排查）.
     */
    public function testWriteFailureIsLoggedAndReturnsFalse(): void
    {
        $logger = new RecordingLogger();

        // SETEX 路径（命令失败 / 连接异常）
        $redis = new FakeRedis();
        $redis->failSetex = true;
        $driver = new RedisDriver(['redis' => $redis]);
        $driver->setLogger($logger);
        $this->assertFalse($driver->storeData('doomed', ['v' => 1], time() + 60));

        // SET 路径（永久条目）
        $redis = new FakeRedis();
        $redis->failSet = true;
        $driver = new RedisDriver(['redis' => $redis]);
        $driver->setLogger($logger);
        $this->assertFalse($driver->storeData('doomed-forever', ['v' => 1], PHP_INT_MAX));

        $this->assertTrue($logger->hasRecord('warning', 'Redis cache write failed'));
    }

    /**
     * 读失败必须按 miss 处理并记录告警（不把 RedisException 抛给业务调用方）.
     */
    public function testReadFailureIsLoggedAndTreatedAsMiss(): void
    {
        $logger = new RecordingLogger();
        $redis = new FakeRedis();
        $redis->failGet = true;
        $driver = new RedisDriver(['redis' => $redis]);
        $driver->setLogger($logger);

        $this->assertSame([], $driver->getData('unreachable'));
        $this->assertTrue($logger->hasRecord('warning', 'Redis cache read failed'));
    }

    /**
     * PSR-16 契约：delete 不存在的键必须返回 true（此前 del 返回 0 被误报为失败）.
     */
    public function testDeleteMissingKeyReturnsTrue(): void
    {
        $driver = $this->createDriver();

        $this->assertTrue($driver->delete('never-stored'));
        $this->assertSame([], $driver->getData('never-stored'));
    }

    /**
     * delete 命中存在的键时删除生效.
     */
    public function testDeleteExistingKeyRemovesIt(): void
    {
        $driver = $this->createDriver();
        $driver->storeData('gone', ['v' => 1], time() + 60);

        $this->assertTrue($driver->delete('gone'));
        $this->assertSame([], $driver->getData('gone'));
    }

    /**
     * 对象条目在 allowed_classes=false 下退化为 __PHP_Incomplete_Class（含嵌套）：
     * 读取必须按 miss 处理并记录告警，而不是把不可用的哑对象返回给调用方.
     */
    public function testIncompleteClassEntryIsTreatedAsMissWithWarning(): void
    {
        $logger = new RecordingLogger();
        $driver = $this->createDriver(['allowed_classes' => false]);
        $driver->setLogger($logger);

        $object = new \stdClass();
        $object->nested = ['deep' => new \DateTimeImmutable()];
        $driver->storeData('obj', ['payload' => $object], time() + 60);

        // 对象反序列化为 __PHP_Incomplete_Class → 按 miss 处理
        $this->assertSame([], $driver->getData('obj'));
        $this->assertTrue($logger->hasRecord('warning', '__PHP_Incomplete_Class'));
    }

    /**
     * 普通标量条目不受 Incomplete-Class 检测影响，正常读取.
     */
    public function testPlainEntryIsNotAffectedByIncompleteClassCheck(): void
    {
        $driver = $this->createDriver(['allowed_classes' => false]);

        $driver->storeData('plain', ['a' => 1, 'b' => ['x' => 'y']], time() + 60);

        $this->assertSame(['a' => 1, 'b' => ['x' => 'y']], $driver->getData('plain')['data'] ?? null);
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
        // 永久条目走不带 EX 的 SET 写入（真实服务端不接受超大 TTL 的 SETEX）
        $driver->clear('real-permanent');
        $this->assertTrue($driver->storeData('real-permanent', ['v' => 2], PHP_INT_MAX));
        $this->assertSame(['v' => 2], $driver->getData('real-permanent')['data'] ?? null);
        $this->assertTrue($driver->clear('real-permanent'));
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
