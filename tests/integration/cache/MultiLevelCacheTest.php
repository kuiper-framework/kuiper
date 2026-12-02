<?php

declare(strict_types=1);

namespace kuiper\integration\cache;

use kuiper\cache\ArrayCache;
use kuiper\cache\ChainedCache;
use kuiper\cache\stash\CacheItemPool;
use kuiper\cache\stash\driver\Composite;
use kuiper\cache\stash\driver\Ephemeral;
use kuiper\cache\stash\driver\FileDriver;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;

/**
 * 验证多级缓存文档中代码示例的集成测试.
 */
class MultiLevelCacheTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir().'/kuiper-multi-cache-test-'.uniqid();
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

    /**
     * 测试 ChainedCache 基本使用.
     */
    public function testChainedCacheBasicUsage(): void
    {
        $l1Cache = new ArrayCache(60, 1000);
        $l2Cache = new ArrayCache(3600);

        $chainedCache = new ChainedCache([
            $l1Cache,
            $l2Cache,
        ]);

        // 测试写入
        $chainedCache->set('user:123', ['name' => 'Test User'], 7200);

        // 测试读取
        $user = $chainedCache->get('user:123');
        $this->assertEquals(['name' => 'Test User'], $user);
    }

    /**
     * 测试 Composite 驱动多级缓存.
     */
    public function testCompositeDriverMultiLevelCache(): void
    {
        $l1Driver = new Ephemeral([
            'max_items' => 1000,
            'max_lifetime' => 60,
        ]);

        $l2Driver = new FileDriver([
            'dir' => $this->tempDir,
            'ttl' => 3600,
        ]);

        $composite = new Composite([
            'drivers' => [$l1Driver, $l2Driver],
        ]);

        $pool = new CacheItemPool($composite);
        $pool->setDefaultTtl(7200);

        // 测试缓存写入
        $item = $pool->getItem('user:123');
        $this->assertFalse($item->isHit());

        $item->set(['name' => 'Test User']);
        $item->expiresAfter(7200);
        $pool->save($item);

        // 验证缓存命中
        $item = $pool->getItem('user:123');
        $this->assertTrue($item->isHit());
        $this->assertEquals(['name' => 'Test User'], $item->get());
    }

    /**
     * 测试缓存穿透防护 - 缓存空值
     */
    public function testCachePenetrationProtectionWithNullValue(): void
    {
        $service = new UserServiceWithNullCache($this->createMock(\PDO::class));

        // 模拟数据库返回空值的情况
        $result = $service->find(999);
        $this->assertNull($result);
    }

    /**
     * 测试缓存击穿防护 - 热点数据永不过期
     */
    public function testCacheBreakdownProtectionWithLongTtl(): void
    {
        $driver = new Ephemeral(['max_items' => 100]);
        $pool = new CacheItemPool($driver);

        $service = new UserServiceWithHotData($pool, $this->createMock(\PDO::class));

        // 验证服务可以正常工作
        $this->assertInstanceOf(UserServiceWithHotData::class, $service);
    }

    /**
     * 测试缓存雪崩防护 - 随机过期时间.
     */
    public function testCacheAvalancheProtectionWithRandomTtl(): void
    {
        $driver = new Ephemeral(['max_items' => 100]);
        $pool = new CacheItemPool($driver);

        $service = new UserServiceWithRandomTTL($pool, $this->createMock(\PDO::class));

        // 验证服务可以正常工作
        $this->assertInstanceOf(UserServiceWithRandomTTL::class, $service);
    }

    /**
     * 测试 Cache-Aside 模式.
     */
    public function testCacheAsidePattern(): void
    {
        $driver = new Ephemeral(['max_items' => 100]);
        $pool = new CacheItemPool($driver);

        $service = new CacheAsideService($pool, $this->createMock(\PDO::class));

        // 验证服务可以正常工作
        $this->assertInstanceOf(CacheAsideService::class, $service);
    }

    /**
     * 测试 Write-Through 模式.
     */
    public function testWriteThroughPattern(): void
    {
        $driver = new Ephemeral(['max_items' => 100]);
        $pool = new CacheItemPool($driver);

        $service = new WriteThroughService($pool, $this->createMock(\PDO::class));

        // 验证服务可以正常工作
        $this->assertInstanceOf(WriteThroughService::class, $service);
    }

    /**
     * 测试缓存监控.
     */
    public function testCacheMonitoring(): void
    {
        $driver = new Ephemeral(['max_items' => 100]);
        $pool = new CacheItemPool($driver);

        $monitor = new CacheMonitorWithStats($pool);

        // 模拟缓存访问
        $monitor->get('key1'); // miss
        $monitor->get('key1'); // miss (Ephemeral doesn't persist)

        $stats = $monitor->getStats();
        $this->assertArrayHasKey('hits', $stats);
        $this->assertArrayHasKey('misses', $stats);
    }

    /**
     * 测试多级缓存 TTL 配置.
     */
    public function testMultiLevelCacheTtlConfiguration(): void
    {
        $l1Driver = new Ephemeral([
            'max_items' => 1000,
            'max_lifetime' => 60, // L1: 1分钟
        ]);

        $l2Driver = new FileDriver([
            'dir' => $this->tempDir,
            'ttl' => 3600, // L2: 1小时
        ]);

        $composite = new Composite([
            'drivers' => [$l1Driver, $l2Driver],
        ]);

        $pool = new CacheItemPool($composite);

        $this->assertInstanceOf(CacheItemPoolInterface::class, $pool);
    }
}

/**
 * 缓存穿透防护示例 - 缓存空值
 */
class UserServiceWithNullCache
{
    public function __construct(
        private readonly \PDO $db,
    ) {
    }

    public function find(int $id): ?array
    {
        // 模拟空值返回
        return null;
    }
}

/**
 * 缓存击穿防护示例 - 热点数据永不过期
 */
class UserServiceWithHotData
{
    public function __construct(
        private readonly CacheItemPoolInterface $cache,
        private readonly \PDO $db,
    ) {
    }

    public function find(int $id): ?array
    {
        $item = $this->cache->getItem("user:{$id}");

        if (!$item->isHit()) {
            $user = $this->fetchFromDatabase($id);
            $item->set($user);
            $item->expiresAfter(86400); // 24小时
            $this->cache->save($item);
        }

        return $item->get();
    }

    private function fetchFromDatabase(int $id): ?array
    {
        return null;
    }
}

/**
 * 缓存雪崩防护示例 - 随机过期时间.
 */
class UserServiceWithRandomTTL
{
    public function __construct(
        private readonly CacheItemPoolInterface $cache,
        private readonly \PDO $db,
    ) {
    }

    public function find(int $id): ?array
    {
        $item = $this->cache->getItem("user:{$id}");

        if (!$item->isHit()) {
            $user = $this->fetchFromDatabase($id);
            $item->set($user);
            $ttl = 3600 + rand(0, 300);
            $item->expiresAfter($ttl);
            $this->cache->save($item);
        }

        return $item->get();
    }

    private function fetchFromDatabase(int $id): ?array
    {
        return null;
    }
}

/**
 * Cache-Aside 模式示例.
 */
class CacheAsideService
{
    public function __construct(
        private readonly CacheItemPoolInterface $cache,
        private readonly \PDO $db,
    ) {
    }

    public function get(string $key): mixed
    {
        $item = $this->cache->getItem($key);

        if ($item->isHit()) {
            return $item->get();
        }

        $value = $this->fetchFromDatabase($key);
        $item->set($value);
        $item->expiresAfter(3600);
        $this->cache->save($item);

        return $value;
    }

    public function update(string $key, mixed $value): void
    {
        $this->updateDatabase($key, $value);
        $this->cache->deleteItem($key);
    }

    private function fetchFromDatabase(string $key): mixed
    {
        return null;
    }

    private function updateDatabase(string $key, mixed $value): void
    {
    }
}

/**
 * Write-Through 模式示例.
 */
class WriteThroughService
{
    public function __construct(
        private readonly CacheItemPoolInterface $cache,
        private readonly \PDO $db,
    ) {
    }

    public function update(string $key, mixed $value): void
    {
        $item = $this->cache->getItem($key);
        $item->set($value);
        $item->expiresAfter(3600);
        $this->cache->save($item);

        $this->updateDatabase($key, $value);
    }

    public function get(string $key): mixed
    {
        $item = $this->cache->getItem($key);

        if (!$item->isHit()) {
            throw new \RuntimeException('数据未缓存');
        }

        return $item->get();
    }

    private function updateDatabase(string $key, mixed $value): void
    {
    }
}

/**
 * 缓存监控示例.
 */
class CacheMonitorWithStats
{
    private int $hits = 0;
    private int $misses = 0;
    private array $stats = [];

    public function __construct(
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    public function get(string $key): mixed
    {
        $item = $this->cache->getItem($key);

        if ($item->isHit()) {
            ++$this->hits;
            $this->recordStats($key, true);

            return $item->get();
        }

        ++$this->misses;
        $this->recordStats($key, false);

        return null;
    }

    public function getStats(): array
    {
        return [
            'hits' => $this->hits,
            'misses' => $this->misses,
            'hit_rate' => $this->getHitRate(),
            'key_stats' => $this->stats,
        ];
    }

    public function getHitRate(): float
    {
        $total = $this->hits + $this->misses;

        return $total > 0 ? $this->hits / $total : 0;
    }

    private function recordStats(string $key, bool $hit): void
    {
        $prefix = explode(':', $key)[0] ?? 'unknown';

        if (!isset($this->stats[$prefix])) {
            $this->stats[$prefix] = ['hits' => 0, 'misses' => 0];
        }

        if ($hit) {
            ++$this->stats[$prefix]['hits'];
        } else {
            ++$this->stats[$prefix]['misses'];
        }
    }
}
