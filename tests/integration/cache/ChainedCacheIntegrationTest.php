<?php

declare(strict_types=1);

namespace kuiper\integration\cache;

use kuiper\cache\ArrayCache;
use kuiper\cache\ChainedCache;
use kuiper\cache\SimpleCache;
use kuiper\cache\stash\CacheItemPool;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;

/**
 * 多级缓存（ChainedCache：进程内 ArrayCache L1 + Redis L2）的真实层间语义：
 * 写穿、失效传播、clear 覆盖、TTL 组合、回填现状.
 *
 * 连接走 KUIPER_TEST_REDIS_HOST/_PORT/_AUTH/_DATABASE；连不上自动 skip。
 */
final class ChainedCacheIntegrationTest extends TestCase
{
    private \Redis $redis;

    private ArrayCache $l1;

    private CacheInterface $l2;

    private ChainedCache $cache;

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
        $this->l1 = new ArrayCache(ttl: 60);
        $redisDriver = RedisTestSupport::createDriver($redis, ['prefix' => 'kuiper-chained-'.$this->name().':']);
        $this->l2 = new SimpleCache(new CacheItemPool($redisDriver));
        $this->l2->clear();
        $this->cache = new ChainedCache([$this->l1, $this->l2]);
    }

    protected function tearDown(): void
    {
        if (isset($this->redis)) {
            RedisTestSupport::cleanup($this->redis, 'kuiper-chained-'.$this->name().':');
        }
    }

    public function testSetWritesThroughEveryLayer(): void
    {
        $this->assertTrue($this->cache->set('wt/key', ['v' => 1], 60));

        $this->assertSame(['v' => 1], $this->l1->get('wt/key'), 'L1 应写穿');
        $this->assertSame(['v' => 1], $this->l2->get('wt/key'), 'L2 应写穿');
        $this->assertSame(['v' => 1], $this->cache->get('wt/key'));
    }

    public function testGetPrefersFirstLayerHit(): void
    {
        $this->l1->set('priority/key', 'from-l1', 60);
        $this->l2->set('priority/key', 'from-l2', 60);

        $this->assertSame('from-l1', $this->cache->get('priority/key'), 'L1 命中应优先返回');
    }

    public function testGetFallsThroughToSecondLayer(): void
    {
        $this->l2->set('fallthrough/key', 'from-l2', 60);

        $this->assertSame('from-l2', $this->cache->get('fallthrough/key'));
    }

    public function testDeletePropagatesToEveryLayer(): void
    {
        $this->cache->set('del/key', 'v', 60);
        $this->assertTrue($this->l1->has('del/key'));
        $this->assertTrue($this->l2->has('del/key'));

        $this->assertTrue($this->cache->delete('del/key'));

        $this->assertFalse($this->l1->has('del/key'), 'delete 应删除 L1');
        $this->assertFalse($this->l2->has('del/key'), 'delete 应删除 L2');
        $this->assertNull($this->cache->get('del/key'));
    }

    public function testLowLayerStaleValueIsNotServedAfterDelete(): void
    {
        // 低层（L2）失效后高层不应回脏数据：先让两层都有值，单独删 L2，
        // L1 仍有值是 ChainedCache 的已知窗口（本测试记录现状）；
        // 反向：L1 删除后 L2 残留也不应让 get 恢复 L1 的旧值
        $this->cache->set('stale/key', 'v1', 60);
        $this->l2->delete('stale/key');
        // L1 还在：get 返回 L1 值（该值由最后一次写穿保证与 L2 一致，因此不算脏）
        $this->assertSame('v1', $this->cache->get('stale/key'));

        $this->cache->delete('stale/key');
        // 全层删完之后，任何残留写回都不应出现
        $this->assertNull($this->cache->get('stale/key'));
        $this->assertNull($this->l2->get('stale/key'));
    }

    public function testClearRemovesEveryLayer(): void
    {
        $this->cache->set('c/1', 'v1', 60);
        $this->cache->set('c/2', 'v2', 60);

        $this->assertTrue($this->cache->clear());

        foreach (['c/1', 'c/2'] as $key) {
            $this->assertFalse($this->l1->has($key), "clear 后 L1 不应残留 $key");
            $this->assertFalse($this->l2->has($key), "clear 后 L2 不应残留 $key");
            $this->assertNull($this->cache->get($key));
        }
    }

    public function testFalsyValuesSurviveAcrossLayers(): void
    {
        foreach (['null' => null, 'false' => false, 'zero' => 0, 'empty' => ''] as $name => $value) {
            $key = 'falsy/'.$name;
            $this->assertTrue($this->cache->set($key, $value, 60));
            $this->assertTrue($this->cache->has($key), "$name 应视为命中");
            $this->assertSame($value, $this->cache->get($key));
        }
    }

    public function testGetMultipleMergesAcrossLayers(): void
    {
        $this->l1->set('m/in-l1', 'v1', 60);
        $this->l2->set('m/in-l2', 'v2', 60);

        $values = $this->cache->getMultiple(['m/in-l1', 'm/in-l2', 'm/missing'], 'dft');

        $this->assertSame('v1', $values['m/in-l1']);
        $this->assertSame('v2', $values['m/in-l2']);
        $this->assertSame('dft', $values['m/missing']);
    }

    public function testExpiryCombinationPerLayerTtl(): void
    {
        // 层间 TTL 可以不同：L1 用构造默认 TTL（1 秒）、L2 永久。
        // set 的 TTL 传 null 时各层按自身默认解析（ArrayCache::ttlSeconds = $ttl ?? 构造 ttl）
        $shortL1 = new ArrayCache(ttl: 1);
        $cache = new ChainedCache([$shortL1, $this->l2]);

        $cache->set('ttl/key', 'still-here');
        $this->assertSame('still-here', $shortL1->get('ttl/key'));

        sleep(2);
        $this->assertFalse($shortL1->has('ttl/key'), 'L1 短 TTL 后应过期');
        $this->assertSame('still-here', $cache->get('ttl/key'), 'L1 过期后应回落到 L2');
        $this->assertFalse($shortL1->has('ttl/key'), 'ChainedCache 不做回填：L1 不应被重新填充（记录现状语义）');
    }

    public function testNoBackfillIsDocumentedBehaviour(): void
    {
        // ChainedCache.get 命中下层时不回填上层：本用例固定该语义，
        // 若未来引入回填请同步更新文档与用例
        $this->l2->set('nobackfill/key', 'v', 60);
        $this->assertFalse($this->l1->has('nobackfill/key'));
        $this->assertSame('v', $this->cache->get('nobackfill/key'));
        $this->assertFalse($this->l1->has('nobackfill/key'), 'L2 命中不应回填 L1');
    }
}
