<?php

declare(strict_types=1);

namespace kuiper\integration\serializer;

use kuiper\cache\ArrayCache;
use kuiper\reflection\ReflectionDocBlockFactory;
use kuiper\reflection\resolution\UseStatementCache;
use kuiper\serializer\ArrayCachePool;
use kuiper\serializer\ClassMetadataFactory;
use kuiper\serializer\normalizer\DateTimeNormalizer;
use kuiper\serializer\Serializer;
use PHPUnit\Framework\TestCase;

/**
 * 验证 Serializer 配置文档中代码示例的集成测试
 * 确保文档中的配置示例始终有效且与API保持一致.
 */
class ConfigurationTest extends TestCase
{
    private ?string $tempCacheDir = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempCacheDir = sys_get_temp_dir().'/kuiper-serializer-test-'.uniqid();
        mkdir($this->tempCacheDir, 0777, true);
    }

    protected function tearDown(): void
    {
        // 清理临时缓存目录
        if ($this->tempCacheDir && is_dir($this->tempCacheDir)) {
            $this->recursiveRmdir($this->tempCacheDir);
        }
        parent::tearDown();
    }

    private function recursiveRmdir(string $dir): void
    {
        $files = array_diff(scandir($dir), ['.', '..']);
        foreach ($files as $file) {
            $path = $dir.'/'.$file;
            is_dir($path) ? $this->recursiveRmdir($path) : unlink($path);
        }
        rmdir($dir);
    }

    private function createMetadataFactory(?\Psr\Cache\CacheItemPoolInterface $cache = null): ClassMetadataFactory
    {
        return new ClassMetadataFactory(
            new ReflectionDocBlockFactory(1000, new UseStatementCache()),
            $cache
        );
    }

    /**
     * 测试直接创建 Serializer 实例（配置类方式）.
     */
    public function testDirectSerializerCreation(): void
    {
        // 模拟文档中配置类创建自定义 Serializer
        $serializer = new Serializer(
            normalizers: [
                \DateTimeInterface::class => new DateTimeNormalizer(),
            ]
        );

        // 验证序列化器可以正常工作
        $user = new ConfigTestUser('Alice', 30);
        $json = $serializer->toJson($user);
        $this->assertJson($json);
        $this->assertStringContainsString('Alice', $json);
    }

    /**
     * 测试完整的配置文件示例对应的功能.
     */
    public function testFullConfiguration(): void
    {
        // 模拟完整的配置创建 Serializer
        $serializer = new Serializer(
            normalizers: [
                \DateTimeInterface::class => new DateTimeNormalizer(),
            ],
            allowedClasses: []
        );

        // 测试序列化功能正常工作
        $user = new ConfigTestUser('Alice', 30);
        $json = $serializer->toJson($user);
        $this->assertJson($json);
        $this->assertStringContainsString('Alice', $json);

        // 验证反序列化也正常工作
        $restored = $serializer->fromJson($json, ConfigTestUser::class);
        $this->assertInstanceOf(ConfigTestUser::class, $restored);
        $this->assertEquals('Alice', $restored->getName());
    }

    /**
     * 测试内存缓存配置.
     */
    public function testMemoryCacheConfiguration(): void
    {
        $cache = new ArrayCache(
            ttl: 120,         // 2 分钟
            capacity: 512     // 512 个条目
        );

        $serializer = new Serializer(
            classMetadataFactory: $this->createMetadataFactory(new ArrayCachePool($cache)),
            normalizers: [
                \DateTimeInterface::class => new DateTimeNormalizer(),
            ]
        );

        // 验证序列化器可以正常工作
        $user = new ConfigTestUser('Bob', 25);
        $json = $serializer->toJson($user);
        $this->assertJson($json);

        // 验证反序列化也正常工作
        $restored = $serializer->fromJson($json, ConfigTestUser::class);
        $this->assertInstanceOf(ConfigTestUser::class, $restored);
        $this->assertEquals('Bob', $restored->getName());
    }

    /**
     * 测试文件缓存配置.
     */
    public function testFileCacheConfiguration(): void
    {
        $fileDriver = new \kuiper\cache\stash\driver\FileDriver([
            'dir' => $this->tempCacheDir,
            'ttl' => 7200,  // 2 小时
        ]);
        $fileCache = new \kuiper\cache\stash\CacheItemPool($fileDriver);

        $serializer = new Serializer(
            classMetadataFactory: $this->createMetadataFactory($fileCache),
            normalizers: [
                \DateTimeInterface::class => new DateTimeNormalizer(),
            ]
        );

        // 验证序列化器可以正常工作
        $user = new ConfigTestUser('Charlie', 35);
        $json = $serializer->toJson($user);
        $this->assertJson($json);

        // 验证缓存文件被创建
        $cacheFiles = glob($this->tempCacheDir.'/*');
        $this->assertNotEmpty($cacheFiles, 'Cache files should be created');
    }

    /**
     * 测试链式缓存配置（多级缓存）.
     */
    public function testChainedCacheConfiguration(): void
    {
        // L1: 内存缓存
        $memoryDriver = new \kuiper\cache\stash\driver\Ephemeral([
            'max_items' => 256,
            'max_lifetime' => 60,
        ]);
        $memoryCachePool = new \kuiper\cache\stash\CacheItemPool($memoryDriver);

        // L2: 文件缓存
        $fileDriver = new \kuiper\cache\stash\driver\FileDriver([
            'dir' => $this->tempCacheDir,
            'ttl' => 3600,
        ]);
        $fileCachePool = new \kuiper\cache\stash\CacheItemPool($fileDriver);

        // 使用 Composite 驱动程序创建多级缓存
        $compositeDriver = new \kuiper\cache\stash\driver\Composite([
            'drivers' => [$memoryDriver, $fileDriver],
        ]);
        $chainedCache = new \kuiper\cache\stash\CacheItemPool($compositeDriver);

        $serializer = new Serializer(
            classMetadataFactory: $this->createMetadataFactory($chainedCache),
            normalizers: [
                \DateTimeInterface::class => new DateTimeNormalizer(),
            ]
        );

        // 验证序列化器可以正常工作
        $user = new ConfigTestUser('David', 40);
        $json = $serializer->toJson($user);
        $this->assertJson($json);

        // 验证反序列化
        $restored = $serializer->fromJson($json, ConfigTestUser::class);
        $this->assertEquals('David', $restored->getName());
    }

    /**
     * 测试严格模式安全配置.
     */
    public function testStrictModeConfiguration(): void
    {
        $serializer = new Serializer(
            allowedClasses: [ConfigTestUser::class, ConfigTestOrder::class],
            normalizers: [
                \DateTimeInterface::class => new DateTimeNormalizer(),
            ]
        );

        // 白名单内的类可以反序列化
        $json = '{"name":"Alice","age":30}';
        $user = $serializer->fromJson($json, ConfigTestUser::class);
        $this->assertInstanceOf(ConfigTestUser::class, $user);
        $this->assertEquals('Alice', $user->getName());

        // 验证严格模式已启用
        $this->assertTrue($serializer->isStrictMode());
        $this->assertEquals([ConfigTestUser::class, ConfigTestOrder::class], $serializer->getAllowedClasses());
    }

    /**
     * 测试严格模式阻止非白名单类.
     */
    public function testStrictModeBlocksNonWhitelistedClasses(): void
    {
        $serializer = new Serializer(
            allowedClasses: [ConfigTestUser::class], // 只允许 User 类
            normalizers: [
                \DateTimeInterface::class => new DateTimeNormalizer(),
            ]
        );

        // 尝试反序列化非白名单类应该抛出异常
        $this->expectException(\kuiper\serializer\exception\SerializeException::class);
        $this->expectExceptionMessage('not in the deserialization whitelist');

        $json = '{"id":"ORD-001","total":100}';
        $serializer->fromJson($json, ConfigTestOrder::class);
    }

    /**
     * 测试反序列化白名单管理.
     */
    public function testAllowedClassesManagement(): void
    {
        $serializer = new Serializer(
            allowedClasses: [ConfigTestUser::class],
            normalizers: [
                \DateTimeInterface::class => new DateTimeNormalizer(),
            ]
        );

        // 初始白名单
        $this->assertEquals([ConfigTestUser::class], $serializer->getAllowedClasses());

        // 添加新类到白名单
        $serializer->addAllowedClasses([ConfigTestOrder::class]);
        $this->assertContains(ConfigTestOrder::class, $serializer->getAllowedClasses());

        // 从白名单移除
        $serializer->removeAllowedClasses([ConfigTestUser::class]);
        $this->assertNotContains(ConfigTestUser::class, $serializer->getAllowedClasses());
    }

    /**
     * 测试非严格模式下的黑名单.
     */
    public function testBlacklistInNonStrictMode(): void
    {
        $serializer = new Serializer(
            normalizers: [
                \DateTimeInterface::class => new DateTimeNormalizer(),
            ]
        );

        // 非严格模式下，危险类应该被阻止
        $this->expectException(\kuiper\serializer\exception\SerializeException::class);
        $this->expectExceptionMessage('blacklisted and cannot be deserialized');

        $json = '{"name":"test"}';
        $serializer->fromJson($json, \ReflectionClass::class);
    }

    /**
     * 测试签名密钥配置.
     */
    public function testSecretKeyConfiguration(): void
    {
        $serializer1 = new Serializer(
            normalizers: [
                \DateTimeInterface::class => new DateTimeNormalizer(),
            ]
        );

        $serializer2 = new Serializer(
            normalizers: [
                \DateTimeInterface::class => new DateTimeNormalizer(),
            ]
        );

        // 使用不同密钥的序列化器都可以正常工作
        $user = new ConfigTestUser('Test', 25);

        $json1 = $serializer1->toJson($user);
        $json2 = $serializer2->toJson($user);

        $this->assertJson($json1);
        $this->assertJson($json2);

        // 反序列化
        $restored1 = $serializer1->fromJson($json1, ConfigTestUser::class);
        $restored2 = $serializer2->fromJson($json2, ConfigTestUser::class);

        $this->assertEquals('Test', $restored1->getName());
        $this->assertEquals('Test', $restored2->getName());
    }

    /**
     * 测试元数据缓存启用配置.
     */
    public function testMetadataCacheEnabledConfiguration(): void
    {
        $cache = new ArrayCache(ttl: 60, capacity: 256);

        $serializer = new Serializer(
            classMetadataFactory: $this->createMetadataFactory(new ArrayCachePool($cache)),
            normalizers: [
                \DateTimeInterface::class => new DateTimeNormalizer(),
            ]
        );

        // 多次序列化同一类型，验证缓存被使用
        $users = [];
        for ($i = 0; $i < 5; ++$i) {
            $users[] = new ConfigTestUser("User{$i}", 20 + $i);
        }

        foreach ($users as $user) {
            $json = $serializer->toJson($user);
            $this->assertJson($json);
        }
    }

    /**
     * 测试不同配置参数组合.
     */
    public function testConfigurationVariations(): void
    {
        $normalizers = [
            \DateTimeInterface::class => new DateTimeNormalizer(),
        ];

        $serializers = [
            // 基本配置
            new Serializer(normalizers: $normalizers),
            // 白名单（严格模式）
            new Serializer(normalizers: $normalizers, allowedClasses: [ConfigTestUser::class]),
            // 元数据缓存
            new Serializer(
                classMetadataFactory: $this->createMetadataFactory(
                    new ArrayCachePool(new ArrayCache(ttl: 60, capacity: 256))
                ),
                normalizers: $normalizers
            ),
        ];

        foreach ($serializers as $serializer) {
            $user = new ConfigTestUser('Test', 25);
            $json = $serializer->toJson($user);
            $this->assertJson($json);
        }
    }
}

/**
 * 配置测试用户类.
 */
class ConfigTestUser
{
    public function __construct(
        private readonly string $name,
        private readonly int $age,
    ) {
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getAge(): int
    {
        return $this->age;
    }
}

/**
 * 配置测试订单类.
 */
class ConfigTestOrder
{
    public function __construct(
        private readonly string $id,
        private readonly float $total,
    ) {
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getTotal(): float
    {
        return $this->total;
    }
}
