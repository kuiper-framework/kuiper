<?php

declare(strict_types=1);

namespace kuiper\integration\cache;

use kuiper\cache\SimpleCache;
use kuiper\cache\stash\CacheItemPool;
use kuiper\cache\stash\driver\Ephemeral;
use kuiper\cache\stash\driver\FileDriver;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\SimpleCache\CacheInterface;

/**
 * 验证缓存配置文档中代码示例的集成测试.
 */
class ConfigurationTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir().'/kuiper-cache-test-'.uniqid();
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
     * 测试内存缓存配置.
     */
    public function testMemoryCacheConfiguration(): void
    {
        $config = [
            'enabled' => true,
            'lifetime' => 60,
            'max_items' => 1000,
            'serialize' => false,
        ];

        // memory.lifetime 原样换算为 max_lifetime（无倍数换算）
        $driver = new Ephemeral([
            'max_items' => $config['max_items'],
            'max_lifetime' => $config['lifetime'],
        ]);

        $pool = new CacheItemPool($driver);

        $this->assertInstanceOf(CacheItemPoolInterface::class, $pool);
    }

    /**
     * 测试文件缓存配置.
     */
    public function testFileCacheConfiguration(): void
    {
        $config = [
            'enabled' => true,
            'dir' => $this->tempDir,
            'ttl' => 3600,
        ];

        $driver = new FileDriver([
            'dir' => $config['dir'],
            'ttl' => $config['ttl'],
        ]);

        $pool = new CacheItemPool($driver);

        $this->assertInstanceOf(CacheItemPoolInterface::class, $pool);
    }

    /**
     * 测试缓存命名空间隔离.
     */
    public function testCacheNamespaceIsolation(): void
    {
        $namespace1 = 'myapp:v1';
        $namespace2 = 'myapp:v2';

        $driver1 = new Ephemeral(['max_items' => 100]);
        $driver2 = new Ephemeral(['max_items' => 100]);

        $pool1 = new CacheItemPool($driver1);
        $pool2 = new CacheItemPool($driver2);

        // 在 pool1 中设置缓存
        $item1 = $pool1->getItem('test:key');
        $item1->set('value1');
        $pool1->save($item1);

        // 在 pool2 中设置相同键的不同值
        $item2 = $pool2->getItem('test:key');
        $item2->set('value2');
        $pool2->save($item2);

        // 验证隔离性
        $this->assertEquals('value1', $pool1->getItem('test:key')->get());
        $this->assertEquals('value2', $pool2->getItem('test:key')->get());
    }

    /**
     * 测试 TTL 配置.
     */
    public function testTtlConfiguration(): void
    {
        $driver = new Ephemeral(['max_items' => 100]);
        $pool = new CacheItemPool($driver);
        $pool->setDefaultTtl(3600);

        $item = $pool->getItem('ttl:test');
        $item->set('value');
        $item->expiresAfter(300); // 5 分钟
        $pool->save($item);

        $this->assertTrue($pool->getItem('ttl:test')->isHit());
    }

    /**
     * 测试缓存命中率监控.
     */
    public function testCacheHitRateMonitoring(): void
    {
        $monitor = new CacheMonitor();

        // 模拟命中
        $monitor->recordHit();
        $monitor->recordHit();
        $monitor->recordMiss();

        $hitRate = $monitor->getHitRate();
        $this->assertEquals(2 / 3, $hitRate);
    }

    /**
     * 测试 PSR-6 缓存池.
     */
    public function testPsr6CachePool(): void
    {
        $driver = new Ephemeral(['max_items' => 100]);
        $pool = new CacheItemPool($driver);

        $this->assertInstanceOf(CacheItemPoolInterface::class, $pool);

        // 测试基本操作
        $item = $pool->getItem('test');
        $item->set('value');
        $pool->save($item);

        $this->assertTrue($pool->getItem('test')->isHit());
        $this->assertEquals('value', $pool->getItem('test')->get());
    }

    /**
     * 测试 PSR-16 简单缓存.
     */
    public function testPsr16SimpleCache(): void
    {
        $driver = new Ephemeral(['max_items' => 100]);
        $pool = new CacheItemPool($driver);
        $cache = new SimpleCache($pool);

        $this->assertInstanceOf(CacheInterface::class, $cache);

        // 测试基本操作
        $cache->set('test', 'value', 60);
        $this->assertEquals('value', $cache->get('test'));
        $cache->delete('test');
        $this->assertNull($cache->get('test'));
    }
}

/**
 * 缓存监控类 - 用于测试命中率监控示例.
 */
class CacheMonitor
{
    private int $hits = 0;
    private int $misses = 0;

    public function recordHit(): void
    {
        ++$this->hits;
    }

    public function recordMiss(): void
    {
        ++$this->misses;
    }

    public function getHitRate(): float
    {
        $total = $this->hits + $this->misses;

        return $total > 0 ? $this->hits / $total : 0;
    }
}
