<?php

declare(strict_types=1);

namespace kuiper\integration\cache;

use Composer\Autoload\ClassLoader;
use kuiper\cache\CacheConfiguration;
use kuiper\di\ConfigDefinitionSource;
use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\SimpleCache\CacheInterface;

/**
 * 验证缓存模块文档中代码示例的集成测试
 * 确保文档中的示例始终有效且与API保持一致.
 *
 * 来源文档: docs/modules/cache/index.md
 */
class IndexTest extends TestCase
{
    private ?string $tempDir = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir().'/kuiper-cache-test-'.uniqid();
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        // 清理临时目录
        if ($this->tempDir && is_dir($this->tempDir)) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->tempDir, \RecursiveDirectoryIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $file) {
                if ($file->isDir()) {
                    rmdir($file->getRealPath());
                } else {
                    unlink($file->getRealPath());
                }
            }
            rmdir($this->tempDir);
        }
        parent::tearDown();
    }

    /**
     * 创建测试用的容器.
     */
    private function createContainer(array $config = []): \Psr\Container\ContainerInterface
    {
        $defaultConfig = [
            'application' => [
                'name' => 'cache-doc-test',
                'cache' => [
                    'namespace' => 'test',
                    'lifetime' => 3600,
                    'memory' => [
                        'enabled' => true,
                        'lifetime' => 60,
                        'max_items' => 1000,
                        'serialize' => false,
                    ],
                    'file' => [
                        'enabled' => true,
                        'dir' => $this->tempDir,
                        'ttl' => 3600,
                    ],
                ],
                'redis' => [
                    'host' => 'localhost',
                    'port' => 6379,
                    'password' => null,
                    'database' => 0,
                ],
            ],
        ];

        $config = array_replace_recursive($defaultConfig, $config);
        $configObj = Config::create($config);

        $classLoader = new ClassLoader();
        $builder = new ContainerBuilder($classLoader, $configObj);

        // 添加 ConfigDefinitionSource 使 $container->get('application.xxx') 可以工作
        $builder->addDefinitions(new ConfigDefinitionSource($configObj));

        $builder->addConfiguration(new CacheConfiguration());

        return $builder->build();
    }

    /**
     * 测试文档中的 PSR-6 缓存池使用示例.
     *
     * 验证可以获取 CacheItemPoolInterface 并使用其基本功能
     */
    public function testPsr6CacheItemPoolUsage(): void
    {
        $container = $this->createContainer();

        // 从容器获取 PSR-6 缓存池
        $cachePool = $container->get(CacheItemPoolInterface::class);

        $this->assertInstanceOf(CacheItemPoolInterface::class, $cachePool);

        // 获取缓存项
        $item = $cachePool->getItem('user:123');

        $this->assertFalse($item->isHit(), '新缓存项应该未命中');

        // 设置缓存值
        $user = ['id' => 123, 'name' => 'John', 'email' => 'john@example.com'];
        $item->set($user);
        $item->expiresAfter(3600);
        $cachePool->save($item);

        // 再次获取缓存项
        $cachedItem = $cachePool->getItem('user:123');

        $this->assertTrue($cachedItem->isHit(), '缓存应该已命中');
        $this->assertEquals($user, $cachedItem->get());
    }

    /**
     * 测试文档中的 PSR-16 简单缓存接口使用示例.
     *
     * 验证可以获取 CacheInterface 并使用其基本功能
     */
    public function testPsr16SimpleCacheUsage(): void
    {
        $container = $this->createContainer();

        // 从容器获取 PSR-16 缓存实例
        $cache = $container->get(CacheInterface::class);

        $this->assertInstanceOf(CacheInterface::class, $cache);

        // 设置缓存
        $userData = ['name' => 'John', 'email' => 'john@example.com'];
        $result = $cache->set('user:123', $userData, 3600);

        $this->assertTrue($result, '设置缓存应该成功');

        // 获取缓存
        $cachedUser = $cache->get('user:123', ['name' => 'Guest']);

        $this->assertEquals($userData, $cachedUser);

        // 删除缓存
        $deleteResult = $cache->delete('user:123');

        $this->assertTrue($deleteResult, '删除缓存应该成功');

        // 验证缓存已删除
        $deletedUser = $cache->get('user:123', ['name' => 'Guest']);

        $this->assertEquals(['name' => 'Guest'], $deletedUser, '删除后应该返回默认值');
    }

    /**
     * 测试缓存配置可以正确加载.
     *
     * 验证配置类可以合并环境变量和默认配置
     */
    public function testCacheConfigurationLoading(): void
    {
        $container = $this->createContainer([
            'application' => [
                'cache' => [
                    'namespace' => 'myapp',
                    'lifetime' => 7200,
                ],
            ],
        ]);

        // 验证容器可以获取缓存实例
        $cachePool = $container->get(CacheItemPoolInterface::class);
        $simpleCache = $container->get(CacheInterface::class);

        $this->assertInstanceOf(CacheItemPoolInterface::class, $cachePool);
        $this->assertInstanceOf(CacheInterface::class, $simpleCache);

        // 验证自定义命名空间配置生效
        $item = $cachePool->getItem('test-key');
        $item->set('test-value');
        $cachePool->save($item);

        $this->assertTrue($cachePool->hasItem('test-key'));
    }

    /**
     * 测试多级缓存配置.
     *
     * 验证内存缓存和文件缓存可以同时启用
     */
    public function testMultiLevelCacheConfiguration(): void
    {
        $container = $this->createContainer([
            'application' => [
                'cache' => [
                    'memory' => [
                        'enabled' => true,
                        'lifetime' => 60,
                        'max_items' => 100,
                    ],
                    'file' => [
                        'enabled' => true,
                        'dir' => $this->tempDir,
                        'ttl' => 3600,
                    ],
                ],
            ],
        ]);

        $cache = $container->get(CacheInterface::class);

        // 测试多级缓存可以正常工作
        $this->assertTrue($cache->set('multi-level-key', 'test-value', 300));
        $this->assertEquals('test-value', $cache->get('multi-level-key'));
    }

    /**
     * 测试缓存过期功能.
     *
     * 验证缓存项可以正确设置过期时间
     */
    public function testCacheExpiration(): void
    {
        $container = $this->createContainer();
        $cachePool = $container->get(CacheItemPoolInterface::class);

        $item = $cachePool->getItem('expiring-key');
        $item->set('expiring-value');
        $item->expiresAfter(1); // 1秒后过期
        $cachePool->save($item);

        // 立即获取应该存在
        $this->assertTrue($cachePool->hasItem('expiring-key'));

        // 等待缓存过期（内存缓存的默认过期时间是1秒）
        sleep(2);

        // 过期后应该不存在
        $expiredItem = $cachePool->getItem('expiring-key');
        $this->assertFalse($expiredItem->isHit());
    }

    /**
     * 测试批量缓存操作.
     *
     * 验证可以批量获取和设置缓存
     */
    public function testBatchCacheOperations(): void
    {
        $container = $this->createContainer();
        $cache = $container->get(CacheInterface::class);

        // 批量设置
        $items = [
            'user:1' => ['id' => 1, 'name' => 'Alice'],
            'user:2' => ['id' => 2, 'name' => 'Bob'],
            'user:3' => ['id' => 3, 'name' => 'Charlie'],
        ];

        $result = $cache->setMultiple($items, 300);
        $this->assertTrue($result);

        // 批量获取
        $keys = ['user:1', 'user:2', 'user:3'];
        $cachedItems = $cache->getMultiple($keys);

        $this->assertCount(3, $cachedItems);
        $this->assertEquals(['id' => 1, 'name' => 'Alice'], $cachedItems['user:1']);
        $this->assertEquals(['id' => 2, 'name' => 'Bob'], $cachedItems['user:2']);
        $this->assertEquals(['id' => 3, 'name' => 'Charlie'], $cachedItems['user:3']);

        // 批量删除
        $deleteResult = $cache->deleteMultiple($keys);
        $this->assertTrue($deleteResult);

        // 验证已删除
        $afterDelete = $cache->getMultiple($keys, null);
        foreach ($afterDelete as $value) {
            $this->assertNull($value);
        }
    }

    /**
     * 测试清空缓存.
     *
     * 验证可以清空所有缓存
     */
    public function testClearCache(): void
    {
        $container = $this->createContainer();
        $cache = $container->get(CacheInterface::class);

        // 设置一些缓存
        $cache->set('key1', 'value1');
        $cache->set('key2', 'value2');

        $this->assertTrue($cache->has('key1'));
        $this->assertTrue($cache->has('key2'));

        // 清空缓存
        $clearResult = $cache->clear();
        $this->assertTrue($clearResult);

        // 验证缓存已清空
        $this->assertNull($cache->get('key1'));
        $this->assertNull($cache->get('key2'));
    }
}
