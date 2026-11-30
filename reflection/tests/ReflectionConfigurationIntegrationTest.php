<?php

declare(strict_types=1);

namespace kuiper\reflection;

use Composer\Autoload\ClassLoader;
use kuiper\cache\CacheConfiguration;
use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;
use kuiper\reflection\resolution\UseStatementCache;
use PHPUnit\Framework\TestCase;

class ReflectionConfigurationIntegrationTest extends TestCase
{
    public function testReflectionConfigurationWithSerializer(): void
    {
        $classLoader = $this->createMock(ClassLoader::class);
        $config = Config::create([]);

        $builder = new ContainerBuilder($classLoader, $config);
        // 添加缓存和反射配置
        $builder->addConfiguration(new CacheConfiguration());
        $builder->addConfiguration(new ReflectionConfiguration());

        $container = $builder->build();

        // 测试 ReflectionDocBlockFactoryInterface 是否正确绑定
        $factory = $container->get(ReflectionDocBlockFactoryInterface::class);
        $this->assertInstanceOf(ReflectionDocBlockFactory::class, $factory);

        // 测试工厂的功能
        $reflectionProperty = new \ReflectionProperty(new class() {
            public string $testProperty = 'test';
        }, 'testProperty');

        $docBlock = $factory->createPropertyDocBlock($reflectionProperty);
        $this->assertInstanceOf(ReflectionPropertyDocBlockInterface::class, $docBlock);

        $reflectionMethod = new \ReflectionMethod(new class() {
            public function testMethod(): string { return 'test'; }
        }, 'testMethod');

        $methodDocBlock = $factory->createMethodDocBlock($reflectionMethod);
        $this->assertInstanceOf(ReflectionMethodDocBlockInterface::class, $methodDocBlock);
    }

    public function testConfigurationCacheSize(): void
    {
        $classLoader = $this->createMock(ClassLoader::class);
        $config = Config::create([
            'application' => [
                'reflection' => [
                    'doc_block_cache_size' => 2000
                ]
            ]
        ]);

        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new CacheConfiguration());
        $builder->addConfiguration(new ReflectionConfiguration());

        $container = $builder->build();

        $factory = $container->get(ReflectionDocBlockFactoryInterface::class);

        $stats = $factory->getCacheStats();
        $this->assertEquals(2000, $stats['max_size']);
    }

    public function testMetadataCacheUsesFileDriver(): void
    {
        $classLoader = $this->createMock(ClassLoader::class);
        $cacheDir = sys_get_temp_dir().'/kuiper-test-metadata-cache-'.uniqid();

        $config = Config::create([
            'application' => [
                'cache' => [
                    'metadata' => [
                        'enabled' => true,
                        'dir' => $cacheDir,
                        'ttl' => 3600,
                    ],
                ],
            ],
        ]);

        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new CacheConfiguration());
        $builder->addConfiguration(new ReflectionConfiguration());

        $container = $builder->build();

        // 获取 metadataCache
        $metadataCache = $container->get('metadataCache');

        // 测试缓存的键值存储
        $testKey = 'test_cache_key_'.uniqid();
        $testValue = ['data' => 'test_value', 'timestamp' => time()];

        $item = $metadataCache->getItem($testKey);
        $item->set($testValue);
        $metadataCache->save($item);

        // 验证缓存文件创建
        $cacheFiles = glob($cacheDir.'/*.cache');
        $this->assertNotEmpty($cacheFiles, '应该创建缓存文件');

        // 读取并验证
        $retrievedItem = $metadataCache->getItem($testKey);
        $this->assertTrue($retrievedItem->isHit(), '缓存应该命中');
        $this->assertEquals($testValue, $retrievedItem->get(), '缓存值应该匹配');

        // 清理
        $metadataCache->deleteItem($testKey);
        if (is_dir($cacheDir)) {
            array_map('unlink', glob($cacheDir.'/*'));
            rmdir($cacheDir);
        }
    }

    public function testUseStatementCachePersistence(): void
    {
        $classLoader = $this->createMock(ClassLoader::class);
        $cacheDir = sys_get_temp_dir().'/kuiper-test-use-statement-cache-'.uniqid();

        $config = Config::create([
            'application' => [
                'cache' => [
                    'metadata' => [
                        'enabled' => true,
                        'dir' => $cacheDir,
                        'ttl' => 3600,
                    ],
                ],
            ],
        ]);

        // 第一个容器：解析并缓存 use statements
        // metadataCache 由 kuiper/cache 提供（reflection 不再强制依赖 cache，
        // 这里显式注册以验证"有 cache 时启用持久化缓存"的集成行为）
        $builder1 = new ContainerBuilder($classLoader, $config);
        $builder1->addConfiguration(new CacheConfiguration());
        $builder1->addConfiguration(new ReflectionConfiguration());
        $container1 = $builder1->build();

        $useStatementCache1 = $container1->get(UseStatementCache::class);

        // 解析一个真实的 PHP 文件
        $testFile = __DIR__.'/fixtures/UseStatementCacheTestFixture.php';
        $this->assertFileExists($testFile, '测试文件应该存在');

        // 第一次解析（应该触发文件解析并缓存）
        $map1 = $useStatementCache1->getUseStatements($testFile);
        $this->assertNotNull($map1, '应该成功解析 use statements');

        // 验证缓存文件已创建
        $cacheFiles = glob($cacheDir.'/*.cache');
        $this->assertNotEmpty($cacheFiles, '应该创建了缓存文件');

        // 清除内存缓存，强制从持久化缓存读取
        $useStatementCache1->clearMemoryCache();

        // 从持久化缓存读取
        $mapFromCache = $useStatementCache1->getUseStatements($testFile);
        $this->assertNotNull($mapFromCache, '应该能从持久化缓存读取');
        $this->assertEquals($map1->toArray(), $mapFromCache->toArray(), '缓存数据应该一致');

        // 第二个容器：验证持久化缓存可以跨容器使用
        $builder2 = new ContainerBuilder($classLoader, $config);
        $builder2->addConfiguration(new CacheConfiguration());
        $builder2->addConfiguration(new ReflectionConfiguration());
        $container2 = $builder2->build();

        $useStatementCache2 = $container2->get(UseStatementCache::class);
        $map2 = $useStatementCache2->getUseStatements($testFile);

        $this->assertNotNull($map2, '新容器应该能从缓存读取');
        $this->assertEquals($map1->toArray(), $map2->toArray(), '跨容器的缓存数据应该一致');

        // 清理测试目录
        if (is_dir($cacheDir)) {
            array_map('unlink', glob($cacheDir.'/*'));
            rmdir($cacheDir);
        }
    }
}
