<?php

declare(strict_types=1);

namespace kuiper\serializer;

use kuiper\cache\ArrayCache;
use kuiper\reflection\ReflectionDocBlockFactory;
use kuiper\reflection\ReflectionDocBlockFactoryInterface;
use kuiper\reflection\resolution\UseStatementCache;
use kuiper\serializer\fixtures\TestClass;
use PHPUnit\Framework\TestCase;

class ClassMetadataFactoryCacheTest extends TestCase
{
    private ReflectionDocBlockFactoryInterface $reflectionDocBlockFactory;

    protected function setUp(): void
    {
        $this->reflectionDocBlockFactory = new ReflectionDocBlockFactory(1000, new UseStatementCache());
    }

    public function testCacheWithArrayCache()
    {
        $cache = new ArrayCachePool(new ArrayCache(60, 256));
        $factory = new ClassMetadataFactory($this->reflectionDocBlockFactory, $cache);

        // 第一次创建 - 应该解析类
        $metadata1 = $factory->create(TestClass::class);
        $this->assertInstanceOf(ClassMetadata::class, $metadata1);
        $this->assertCount(2, $metadata1->getGetters());

        // 第二次获取 - 应该从内存缓存获取
        $metadata2 = $factory->create(TestClass::class);
        $this->assertSame($metadata1, $metadata2);

        // 清除内存缓存
        $factory->clearCache();

        // 第三次获取 - 应该从 ArrayCache 获取
        $metadata3 = $factory->create(TestClass::class);
        $this->assertEquals($metadata1, $metadata3);
        $this->assertNotSame($metadata1, $metadata3);
    }

    public function testCacheSavesClassMetadata()
    {
        $arrayCache = new ArrayCache(60, 256);
        $cache = new ArrayCachePool($arrayCache);
        $factory = new ClassMetadataFactory($this->reflectionDocBlockFactory, $cache);

        // 创建元数据
        $metadata = $factory->create(TestClass::class);

        // 直接从缓存读取
        // 缓存键实现细节从 str_replace 改为 sha256（修复 A\B_C 与 A_B\C 碰撞），
        // 此处同步改为复用工厂实现
        $getCacheKey = new \ReflectionMethod(ClassMetadataFactory::class, 'getCacheKey');
        $cacheKey = $getCacheKey->invoke($factory, TestClass::class);
        $cachedData = $arrayCache->get($cacheKey);

        $this->assertIsArray($cachedData);
        $this->assertArrayHasKey('className', $cachedData);
        $this->assertArrayHasKey('getters', $cachedData);
        $this->assertArrayHasKey('setters', $cachedData);
        $this->assertArrayHasKey('constructorArgs', $cachedData);
        $this->assertSame(TestClass::class, $cachedData['className']);
    }

    public function testCacheWithoutCache()
    {
        $factory = new ClassMetadataFactory($this->reflectionDocBlockFactory, null);

        $metadata1 = $factory->create(TestClass::class);
        $metadata2 = $factory->create(TestClass::class);

        // 应该从内存缓存获取，同一个实例
        $this->assertSame($metadata1, $metadata2);
    }

    public function testClearSpecificClassCache()
    {
        $cache = new ArrayCachePool(new ArrayCache(60, 256));
        $factory = new ClassMetadataFactory($this->reflectionDocBlockFactory, $cache);

        $metadata1 = $factory->create(TestClass::class);
        $factory->clearCache(TestClass::class);

        $metadata2 = $factory->create(TestClass::class);

        // 不应该是同一个实例，因为缓存被清除了
        $this->assertNotSame($metadata1, $metadata2);
    }

    public function testClearAllCache()
    {
        $cache = new ArrayCachePool(new ArrayCache(60, 256));
        $factory = new ClassMetadataFactory($this->reflectionDocBlockFactory, $cache);

        $metadata1 = $factory->create(TestClass::class);
        $factory->clearCache();

        $metadata2 = $factory->create(TestClass::class);

        // 不应该是同一个实例
        $this->assertNotSame($metadata1, $metadata2);
    }

    /**
     * 第二个实例读暖缓存：生产默认 CACHE_METADATA_ENABLED=true，第二个进程
     * 构建工厂后从持久缓存读取元数据。重建路径此前先 new ClassMetadata($className)
     * 再调 __unserialize，private readonly $className 被二次赋值抛 \Error
     * （catch(\Exception) 接不住，进程直接 fatal）。注意不要 clearCache——
     * clearCache 会连持久缓存一起删，掩盖该路径（原测试盲区）.
     */
    public function testSecondFactoryReadsWarmCache(): void
    {
        $cache = new ArrayCachePool(new ArrayCache(60, 256));
        $metadata1 = (new ClassMetadataFactory($this->reflectionDocBlockFactory, $cache))->create(TestClass::class);

        // 新工厂实例：内存缓存为空，必须走持久缓存读取路径
        $metadata2 = (new ClassMetadataFactory($this->reflectionDocBlockFactory, $cache))->create(TestClass::class);

        $this->assertInstanceOf(ClassMetadata::class, $metadata2);
        $this->assertEquals($metadata1, $metadata2);
        $this->assertSame(TestClass::class, $metadata2->getClassName());
        $this->assertCount(2, $metadata2->getGetters());
    }

    /**
     * 暖缓存含损坏数据时按 miss 处理并重建（\Error 也要兜底，不能 fatal）.
     */
    public function testCorruptedWarmCacheFallsBackToRebuild(): void
    {
        $arrayCache = new ArrayCache(60, 256);
        $cache = new ArrayCachePool($arrayCache);
        $factory = new ClassMetadataFactory($this->reflectionDocBlockFactory, $cache);
        $factory->create(TestClass::class);

        $getCacheKey = new \ReflectionMethod(ClassMetadataFactory::class, 'getCacheKey');
        // 破坏缓存数据：缺 className 字段（重建入口必须校验并抛异常，
        // 由 readFromCache 按 miss 兜底）
        $arrayCache->set($getCacheKey->invoke($factory, TestClass::class), ['getters' => []]);

        $metadata = (new ClassMetadataFactory($this->reflectionDocBlockFactory, $cache))->create(TestClass::class);

        $this->assertSame(TestClass::class, $metadata->getClassName());
    }
}
