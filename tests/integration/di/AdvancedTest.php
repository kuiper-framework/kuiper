<?php

declare(strict_types=1);

namespace kuiper\integration\di;

use Composer\Autoload\ClassLoader;

use function DI\create;

use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;
use kuiper\integration\di\fixtures\AdvancedDatabaseConfiguration;
use kuiper\integration\di\fixtures\AdvancedRepositoryConfiguration;
// Fixtures
use kuiper\integration\di\fixtures\ArrayCache;
use kuiper\integration\di\fixtures\CacheConfiguration;
use kuiper\integration\di\fixtures\CacheInterface;
use kuiper\integration\di\fixtures\CircularConfigurationA;
use kuiper\integration\di\fixtures\CircularConfigurationB;
use kuiper\integration\di\fixtures\CircularServiceA;
use kuiper\integration\di\fixtures\Connection;
use kuiper\integration\di\fixtures\HeavyService;
use kuiper\integration\di\fixtures\LazyService;
use kuiper\integration\di\fixtures\MultiDependencyConfiguration;
use kuiper\integration\di\fixtures\RedisCache;
use kuiper\integration\di\fixtures\UserRepository;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * 验证 DI 高级特性文档中代码示例的集成测试
 * 确保文档中的示例始终有效且与API保持一致.
 */
class AdvancedTest extends TestCase
{
    private ?ClassLoader $classLoader = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classLoader = new ClassLoader();
        $this->classLoader->setPsr4('kuiper\\integration\\di\\fixtures\\', __DIR__.'/fixtures/');
    }

    /**
     * 测试配置依赖管理 - dependsOn 属性确保配置类按正确顺序加载.
     */
    public function testConfigurationDependsOn(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->useAttributes(true);

        // 添加配置类（按任意顺序添加）
        $builder->addConfiguration(new AdvancedRepositoryConfiguration());
        $builder->addConfiguration(new AdvancedDatabaseConfiguration());

        $container = $builder->build();

        // RepositoryConfiguration 依赖于 DatabaseConfiguration 的 db.connection
        $userRepository = $container->get(UserRepository::class);
        $this->assertInstanceOf(UserRepository::class, $userRepository);
    }

    /**
     * 测试多依赖配置.
     */
    public function testMultiDependencyConfiguration(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->useAttributes(true);

        $builder->addConfiguration(new AdvancedDatabaseConfiguration());
        $builder->addConfiguration(new CacheConfiguration());
        $builder->addConfiguration(new MultiDependencyConfiguration());

        $container = $builder->build();

        // 验证所有依赖配置都已加载
        $connection = $container->get('db.connection');
        $this->assertInstanceOf(Connection::class, $connection);

        $cache = $container->get(CacheInterface::class);
        $this->assertInstanceOf(CacheInterface::class, $cache);
    }

    /**
     * 测试延迟加载定义 - 注意：需要安装 proxy-manager 库.
     *
     * @requires extension json
     */
    public function testLazyDefinition(): void
    {
        // 检查是否安装了 proxy-manager
        if (!class_exists(\ProxyManager\Factory\LazyLoadingValueHolderFactory::class)) {
            $this->markTestSkipped('ocramius/proxy-manager library is not installed');
        }

        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);

        // 使用延迟加载
        $builder->addDefinitions([
            HeavyService::class => create(HeavyService::class)->lazy(),
        ]);

        $container = $builder->build();

        // 获取服务
        $service = $container->get(HeavyService::class);
        $this->assertInstanceOf(HeavyService::class, $service);
    }

    /**
     * 测试 HeavyService 可以正确创建.
     */
    public function testHeavyServiceCreation(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);

        // 添加 HeavyService 定义
        $builder->addDefinitions([
            HeavyService::class => create(HeavyService::class),
        ]);

        $container = $builder->build();

        $heavyService = $container->get(HeavyService::class);
        $this->assertInstanceOf(HeavyService::class, $heavyService);
        $this->assertTrue($heavyService->isInitialized());
    }

    /**
     * 测试 Bean 感知注入.
     */
    public function testBeanAwareInjection(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->useAttributes(true);

        // 先添加 CacheConfiguration，确保 Bean 被定义
        $builder->addConfiguration(new CacheConfiguration());
        $builder->addConfiguration(new AdvancedDatabaseConfiguration());

        $container = $builder->build();

        // 验证 redisCacheBean 存在
        $this->assertTrue($container->has('redisCacheBean'));

        // 验证 redisCacheBean 是 RedisCache 类型
        $redisCache = $container->get('redisCacheBean');
        $this->assertInstanceOf(RedisCache::class, $redisCache);
    }

    /**
     * 测试容器 has() 方法.
     */
    public function testContainerHas(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->useAttributes(true);
        $builder->componentScan(['kuiper\\integration\\di\\fixtures']);

        $container = $builder->build();

        // 检查服务是否存在
        $this->assertTrue($container->has(LazyService::class));
        $this->assertTrue($container->has(HeavyService::class));

        // 检查不存在的类
        $this->assertFalse($container->has('NonExistentClass'));
    }

    /**
     * 测试动态定义.
     */
    public function testDynamicDefinitions(): void
    {
        $config = Config::create([
            'application' => [
                'name' => 'test',
                'cache' => [
                    'driver' => 'array',
                ],
            ],
        ]);
        $builder = new ContainerBuilder($this->classLoader, $config);

        // 添加条件化定义
        $builder->addDefinitions([
            CacheInterface::class => function (ContainerInterface $c) {
                if ('redis' === $c->get('application.cache.driver')) {
                    return new RedisCache('redis://localhost');
                }

                return new ArrayCache();
            },
        ]);

        $container = $builder->build();

        $cache = $container->get(CacheInterface::class);
        $this->assertInstanceOf(ArrayCache::class, $cache);
    }

    /**
     * 测试定义源优先级 - PHP-DI 中后添加的定义优先级更高.
     */
    public function testDefinitionPriority(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);

        // 第一个定义 - ArrayCache（会被后面的定义覆盖）
        $builder->addDefinitions([
            CacheInterface::class => create(ArrayCache::class),
        ]);

        // 第二个定义 - RedisCache（后添加的定义优先级更高，会覆盖前面的定义）
        $builder->addDefinitions([
            CacheInterface::class => create(RedisCache::class)->constructor('redis://localhost'),
        ]);

        $container = $builder->build();

        $cache = $container->get(CacheInterface::class);
        // PHP-DI 中后添加的定义优先级更高
        $this->assertInstanceOf(RedisCache::class, $cache);
    }

    /**
     * 测试循环依赖检测 - Configuration 之间的循环依赖应该抛出异常.
     */
    public function testCircularDependencyDetection(): void
    {
        $this->expectException(\DI\DependencyException::class);

        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->useAttributes(true);

        // 添加循环依赖的配置类
        $builder->addConfiguration(new CircularConfigurationA());
        $builder->addConfiguration(new CircularConfigurationB());

        $container = $builder->build();

        // 尝试获取服务， 应该抛出循环依赖异常
        $container->get(CircularServiceA::class);
    }

    /**
     * 测试获取服务的类名.
     */
    public function testGetServiceClass(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->useAttributes(true);

        // 添加 HeavyService 定义
        $builder->addDefinitions([
            HeavyService::class => create(HeavyService::class),
        ]);

        $builder->componentScan(['kuiper\\integration\\di\\fixtures']);

        $container = $builder->build();

        $service = $container->get(HeavyService::class);
        $className = get_class($service);

        $this->assertEquals(HeavyService::class, $className);
    }
}
