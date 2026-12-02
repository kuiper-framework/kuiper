<?php

declare(strict_types=1);

namespace kuiper\integration\cache;

use DateInterval;
use kuiper\cache\ArrayCache;
use kuiper\cache\SimpleCache;
use kuiper\cache\stash\CacheItemPool;
use kuiper\cache\stash\driver\Ephemeral;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\SimpleCache\CacheInterface;

/**
 * 验证缓存 PSR-6/PSR-16 实现文档中代码示例的集成测试.
 *
 * @covers \kuiper\cache\stash\CacheItemPool
 * @covers \kuiper\cache\SimpleCache
 */
class PsrImplementationTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir().'/kuiper-cache-psr-test-'.uniqid();
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            $this->recursiveDelete($this->tempDir);
        }
        parent::tearDown();
    }

    private function recursiveDelete(string $dir): void
    {
        $files = array_diff(scandir($dir), ['.', '..']);
        foreach ($files as $file) {
            $path = $dir.'/'.$file;
            is_dir($path) ? $this->recursiveDelete($path) : unlink($path);
        }
        rmdir($dir);
    }

    private function createCachePool(): CacheItemPoolInterface
    {
        $driver = new Ephemeral(['max_items' => 1000]);

        return new CacheItemPool($driver);
    }

    private function createSimpleCache(): CacheInterface
    {
        $driver = new Ephemeral(['max_items' => 1000]);
        $pool = new CacheItemPool($driver);

        return new SimpleCache($pool);
    }

    /**
     * 测试 PSR-6 基本使用示例.
     */
    public function testPsr6BasicUsage(): void
    {
        $cache = $this->createCachePool();

        // 获取缓存项
        $item = $cache->getItem('user:123');

        // 检查缓存是否命中
        if (!$item->isHit()) {
            // 缓存未命中，获取数据并设置缓存
            $user = [
                'id' => 123,
                'name' => 'John Doe',
                'email' => 'john@example.com',
            ];

            $item->set($user);
            $item->expiresAfter(3600); // 1小时后过期
            $cache->save($item);
        }

        // 获取缓存值
        $user = $item->get();
        $this->assertEquals([
            'id' => 123,
            'name' => 'John Doe',
            'email' => 'john@example.com',
        ], $user);
    }

    /**
     * 测试 PSR-6 批量操作示例.
     */
    public function testPsr6BatchOperations(): void
    {
        $cache = $this->createCachePool();

        // 准备测试数据
        foreach (['user:1', 'user:2', 'user:3'] as $key) {
            $item = $cache->getItem($key);
            $id = (int) explode(':', $key)[1];
            $item->set(['id' => $id, 'name' => "User{$id}"]);
            $item->expiresAfter(3600);
            $cache->save($item);
        }

        // 批量获取缓存项
        $keys = ['user:1', 'user:2', 'user:3'];
        $items = $cache->getItems($keys);

        $count = 0;
        foreach ($items as $key => $item) {
            $this->assertTrue($item->isHit());
            $this->assertArrayHasKey('name', $item->get());
            ++$count;
        }
        $this->assertEquals(3, $count);
    }

    /**
     * 测试 PSR-6 延迟保存示例.
     */
    public function testPsr6DeferredSave(): void
    {
        $cache = $this->createCachePool();

        // 批量延迟保存
        $keys = ['config:db', 'config:cache', 'config:redis'];
        foreach ($keys as $key) {
            $item = $cache->getItem($key);
            $config = ['name' => $key, 'value' => 'test'];
            $item->set($config);
            $item->expiresAfter(86400); // 24小时

            // 延迟保存，不立即写入
            $result = $cache->saveDeferred($item);
            $this->assertTrue($result);
        }

        // 一次性提交所有延迟保存的项
        $result = $cache->commit();
        $this->assertTrue($result);

        // 验证缓存已保存
        foreach ($keys as $key) {
            $item = $cache->getItem($key);
            $this->assertTrue($item->isHit());
        }
    }

    /**
     * 测试 PSR-6 检查和删除缓存项.
     */
    public function testPsr6CheckAndDelete(): void
    {
        $cache = $this->createCachePool();

        // 准备测试数据
        $item = $cache->getItem('user:123');
        $item->set(['name' => 'Test']);
        $item->expiresAfter(3600);
        $cache->save($item);

        // 检查单个缓存项
        $this->assertTrue($cache->hasItem('user:123'));

        // 删除单个缓存项
        $cache->deleteItem('user:123');
        $this->assertFalse($cache->hasItem('user:123'));

        // 测试批量删除
        foreach (['user:1', 'user:2', 'user:3'] as $key) {
            $item = $cache->getItem($key);
            $item->set(['name' => 'Test']);
            $cache->save($item);
        }
        $cache->deleteItems(['user:1', 'user:2', 'user:3']);

        $this->assertFalse($cache->hasItem('user:1'));
        $this->assertFalse($cache->hasItem('user:2'));
        $this->assertFalse($cache->hasItem('user:3'));

        // 测试清空所有缓存
        $item = $cache->getItem('test');
        $item->set('value');
        $cache->save($item);
        $this->assertTrue($cache->hasItem('test'));

        $cache->clear();
        $this->assertFalse($cache->hasItem('test'));
    }

    /**
     * 测试 PSR-6 expiresAfter 相对过期时间.
     */
    public function testPsr6ExpiresAfter(): void
    {
        $cache = $this->createCachePool();

        $item = $cache->getItem('user:test');
        $item->set(['name' => 'Test']);
        $item->expiresAfter(300); // 5分钟后过期
        $cache->save($item);

        // 应该命中
        $item = $cache->getItem('user:test');
        $this->assertTrue($item->isHit());

        // 使用 DateInterval
        $item2 = $cache->getItem('user:test2');
        $item2->set(['name' => 'Test2']);
        $item2->expiresAfter(new \DateInterval('PT1H')); // 1小时
        $cache->save($item2);

        $item2 = $cache->getItem('user:test2');
        $this->assertTrue($item2->isHit());
    }

    /**
     * 测试 PSR-6 expiresAt 绝对过期时间.
     */
    public function testPsr6ExpiresAt(): void
    {
        $cache = $this->createCachePool();

        $item = $cache->getItem('report:daily');
        $item->set(['data' => 'report']);

        // 设置到明天午夜过期
        $midnight = new \DateTime('tomorrow 00:00:00');
        $item->expiresAt($midnight);
        $cache->save($item);

        $item = $cache->getItem('report:daily');
        $this->assertTrue($item->isHit());
        $this->assertEquals(['data' => 'report'], $item->get());
    }

    /**
     * 测试 PSR-16 基本使用示例.
     */
    public function testPsr16BasicUsage(): void
    {
        $cache = $this->createSimpleCache();

        // 设置缓存
        $user = [
            'id' => 123,
            'name' => 'John Doe',
            'email' => 'john@example.com',
        ];
        $result = $cache->set('user:123', $user, 3600);
        $this->assertTrue($result);

        // 获取缓存
        $cachedUser = $cache->get('user:123', ['name' => 'Guest']);
        $this->assertEquals($user, $cachedUser);

        // 检查缓存是否存在
        $this->assertTrue($cache->has('user:123'));

        // 删除缓存
        $cache->delete('user:123');
        $this->assertFalse($cache->has('user:123'));
    }

    /**
     * 测试 PSR-16 批量操作示例.
     */
    public function testPsr16BatchOperations(): void
    {
        $cache = $this->createSimpleCache();

        // 批量设置缓存
        $users = [
            'user:1' => ['id' => 1, 'name' => 'Alice'],
            'user:2' => ['id' => 2, 'name' => 'Bob'],
            'user:3' => ['id' => 3, 'name' => 'Charlie'],
        ];
        $result = $cache->setMultiple($users, 3600);
        $this->assertTrue($result);

        // 批量获取缓存
        $keys = ['user:1', 'user:2', 'user:3'];
        $cachedUsers = $cache->getMultiple($keys, ['name' => 'Unknown']);

        $count = 0;
        foreach ($cachedUsers as $user) {
            $this->assertArrayHasKey('name', $user);
            ++$count;
        }
        $this->assertEquals(3, $count);

        // 批量删除缓存
        $cache->deleteMultiple(['user:1', 'user:2', 'user:3']);
        $this->assertFalse($cache->has('user:1'));
        $this->assertFalse($cache->has('user:2'));
        $this->assertFalse($cache->has('user:3'));

        // 清空所有缓存
        $cache->set('test', 'value');
        $this->assertTrue($cache->has('test'));
        $cache->clear();
        $this->assertFalse($cache->has('test'));
    }

    /**
     * 测试 PSR-16 使用 DateInterval 设置 TTL.
     */
    public function testPsr16DateInterval(): void
    {
        $cache = $this->createSimpleCache();

        // 使用 DateInterval 设置 30 分钟过期
        $result = $cache->set(
            'session:abc123',
            ['user_id' => 123],
            new \DateInterval('PT30M')
        );
        $this->assertTrue($result);

        $this->assertEquals(['user_id' => 123], $cache->get('session:abc123'));
    }

    /**
     * 测试缓存命中率统计示例.
     */
    public function testCacheHitRate(): void
    {
        $cache = $this->createCachePool();

        // 设置一些缓存数据
        foreach (['key1', 'key2', 'key3'] as $key) {
            $item = $cache->getItem($key);
            $item->set("value_{$key}");
            $cache->save($item);
        }

        $hits = 0;
        $misses = 0;

        // 模拟缓存访问
        $keys = ['key1', 'key2', 'key3', 'missing1', 'missing2'];
        foreach ($keys as $key) {
            $item = $cache->getItem($key);
            if ($item->isHit()) {
                ++$hits;
            } else {
                ++$misses;
            }
        }

        $total = $hits + $misses;
        $hitRate = $total > 0 ? $hits / $total : 0;

        $this->assertEquals(3, $hits);
        $this->assertEquals(2, $misses);
        $this->assertEquals(0.6, $hitRate);
    }

    /**
     * 测试多级缓存设置不同的 TTL.
     */
    public function testMultiLevelCacheWithDifferentTtl(): void
    {
        // L1 内存缓存 - 短 TTL
        $l1Cache = new ArrayCache(ttl: 1);

        // L2 使用 Ephemeral - 较长 TTL
        $l2Driver = new Ephemeral([
            'max_items' => 1000,
            'max_lifetime' => 3600,  // 1 小时
        ]);
        $l2Cache = new CacheItemPool($l2Driver);

        // L1 设置数据
        $l1Cache->set('test:key', 'l1-value', 1);
        $this->assertEquals('l1-value', $l1Cache->get('test:key'));

        // L2 设置数据
        $item = $l2Cache->getItem('test:key');
        $item->set('l2-value');
        $item->expiresAfter(3600);
        $l2Cache->save($item);

        $item = $l2Cache->getItem('test:key');
        $this->assertTrue($item->isHit());
        $this->assertEquals('l2-value', $item->get());
    }
}
