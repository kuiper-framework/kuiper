<?php

declare(strict_types=1);

namespace kuiper\integration\cache;

use kuiper\cache\ArrayCache;
use kuiper\cache\stash\CacheItemPool;
use kuiper\cache\stash\driver\Composite;
use kuiper\cache\stash\driver\Ephemeral;
use kuiper\cache\stash\driver\FileDriver;
use PHPUnit\Framework\TestCase;

/**
 * 验证缓存驱动文档中代码示例的集成测试
 * 确保文档中的示例始终有效且与API保持一致.
 *
 * @covers \kuiper\cache\ArrayCache
 * @covers \kuiper\cache\stash\CacheItemPool
 * @covers \kuiper\cache\stash\driver\Ephemeral
 * @covers \kuiper\cache\stash\driver\FileDriver
 * @covers \kuiper\cache\stash\driver\Composite
 */
class CacheDriversTest extends TestCase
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
        // Clean up temp directory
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
     * 测试 ArrayCache 配置示例.
     */
    public function testArrayCacheConfiguration(): void
    {
        $cache = new ArrayCache(
            ttl: 60,           // 默认 TTL（秒）
            capacity: 256,     // 最大缓存项数
            fillRate: 0.6,     // 清理后保留比例
            timeFactory: 'time' // 时间函数
        );

        $this->assertInstanceOf(ArrayCache::class, $cache);
    }

    /**
     * 测试 ArrayCache 完整使用示例.
     */
    public function testArrayCacheUsage(): void
    {
        $cache = new ArrayCache(
            ttl: 300,
            capacity: 1000
        );

        // 设置缓存
        $cache->set('user:123', ['name' => 'John'], 600);

        // 获取缓存
        $user = $cache->get('user:123');
        $this->assertEquals(['name' => 'John'], $user);

        // 批量操作
        $cache->setMultiple([
            'user:1' => ['name' => 'Alice'],
            'user:2' => ['name' => 'Bob'],
        ]);

        $this->assertEquals(['name' => 'Alice'], $cache->get('user:1'));
        $this->assertEquals(['name' => 'Bob'], $cache->get('user:2'));

        // 检查缓存是否存在
        $this->assertTrue($cache->has('user:123'));

        // 删除缓存
        $cache->delete('user:123');
        $this->assertFalse($cache->has('user:123'));
    }

    /**
     * 测试 Ephemeral 配置示例.
     */
    public function testEphemeralConfiguration(): void
    {
        $driver = new Ephemeral([
            'max_items' => 1000,        // 最大缓存项数
            'serialize' => true,      // 是否序列化
            'fill_rate' => 0.6,         // 清理后保留比例
            'max_lifetime' => 7200,     // 最大生命周期（秒）
            'time_factory' => 'time',   // 时间函数
        ]);

        $this->assertInstanceOf(Ephemeral::class, $driver);
    }

    /**
     * 测试 Ephemeral 完整使用示例.
     */
    public function testEphemeralUsage(): void
    {
        $driver = new Ephemeral([
            'max_items' => 10000,
            'serialize' => true,
            'max_lifetime' => 3600,
        ]);

        $pool = new CacheItemPool($driver);

        // 使用缓存池
        $item = $pool->getItem('config:database');
        if (!$item->isHit()) {
            $config = ['host' => 'localhost', 'port' => 3306];
            $item->set($config);
            $item->expiresAfter(1800);
            $pool->save($item);
        }

        $config = $item->get();
        $this->assertEquals(['host' => 'localhost', 'port' => 3306], $config);
    }

    /**
     * 测试 Ephemeral 容量管理配置.
     */
    public function testEphemeralCapacityManagement(): void
    {
        // 容量管理配置
        $driver = new Ephemeral([
            'max_items' => 1000,    // 最大 1000 项
            'fill_rate' => 0.6,     // 清理后保留 60%
        ]);

        $this->assertInstanceOf(Ephemeral::class, $driver);
    }

    /**
     * 测试 FileDriver 配置示例.
     */
    public function testFileDriverConfiguration(): void
    {
        $driver = new FileDriver([
            'dir' => $this->tempDir,    // 缓存目录
            'ttl' => 3600,            // 默认 TTL（秒）
        ]);

        $this->assertInstanceOf(FileDriver::class, $driver);
    }

    /**
     * 测试 FileDriver 完整使用示例.
     */
    public function testFileDriverUsage(): void
    {
        $driver = new FileDriver([
            'dir' => $this->tempDir,
            'ttl' => 7200,
        ]);

        $pool = new CacheItemPool($driver);

        // 使用缓存
        $item = $pool->getItem('report:daily');
        if (!$item->isHit()) {
            $report = ['data' => 'daily report content'];
            $item->set($report);
            $item->expiresAfter(86400); // 24 小时
            $pool->save($item);
        }

        $report = $item->get();
        $this->assertEquals(['data' => 'daily report content'], $report);
    }

    /**
     * 测试 Composite 多级缓存示例.
     */
    public function testCompositeUsage(): void
    {
        // 创建各级驱动
        $level1 = new Ephemeral(['max_items' => 1000]);
        $level2 = new FileDriver(['dir' => $this->tempDir]);

        // 组合驱动
        $composite = new Composite([
            'drivers' => [$level1, $level2],
        ]);

        $pool = new CacheItemPool($composite);

        // 使用多级缓存
        $item = $pool->getItem('user:123');
        if (!$item->isHit()) {
            $user = ['id' => 123, 'name' => 'Test User'];
            $item->set($user);
            $item->expiresAfter(3600);
            $pool->save($item);  // 自动写入所有级别
        }

        $user = $item->get();  // 从 L1 读取
        $this->assertEquals(['id' => 123, 'name' => 'Test User'], $user);
    }

    /**
     * 测试 ArrayCache 容量限制.
     */
    public function testArrayCacheCapacity(): void
    {
        $cache = new ArrayCache(
            ttl: 300,
            capacity: 5
        );

        // 添加超过容量的项
        for ($i = 1; $i <= 10; ++$i) {
            $cache->set("key:$i", "value:$i");
        }

        // 应该只有部分缓存存在（容量为5）
        $hitCount = 0;
        for ($i = 1; $i <= 10; ++$i) {
            if ($cache->has("key:$i")) {
                ++$hitCount;
            }
        }

        // 容量限制为5，应该有约5项保留
        $this->assertLessThanOrEqual(5, $hitCount);
    }

    /**
     * 测试缓存过期
     */
    public function testCacheExpiration(): void
    {
        $cache = new ArrayCache(
            ttl: 1  // 1秒过期
        );

        $cache->set('expire:test', 'value', 1);
        $this->assertTrue($cache->has('expire:test'));
        $this->assertEquals('value', $cache->get('expire:test'));

        // 等待过期
        sleep(2);

        $this->assertFalse($cache->has('expire:test'));
    }
}
