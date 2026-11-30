<?php

declare(strict_types=1);

namespace kuiper\integration\di;

use Composer\Autoload\ClassLoader;
use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;
use kuiper\integration\di\fixtures\BeanDefinitionConfiguration;
use kuiper\integration\di\fixtures\CacheConfiguration;
use kuiper\integration\di\fixtures\CacheInterface;
use kuiper\integration\di\fixtures\ClientConfiguration;
use kuiper\integration\di\fixtures\Connection;
use kuiper\integration\di\fixtures\DatabaseConfiguration;
use kuiper\integration\di\fixtures\HttpClientFactory;
use kuiper\integration\di\fixtures\MemcachedCache;
use kuiper\integration\di\fixtures\MockHttpClient;
use kuiper\integration\di\fixtures\RedisCache;
use kuiper\integration\di\fixtures\ServiceConfiguration;
use kuiper\integration\di\fixtures\UserRepository;
use kuiper\integration\di\fixtures\UserService;
use PHPUnit\Framework\TestCase;

/**
 * 验证 Bean 定义文档中代码示例的集成测试
 * 确保文档中的示例始终有效且与API保持一致.
 */
class BeanDefinitionTest extends TestCase
{
    /**
     * 测试文档中的基本 Bean 定义示例.
     */
    public function testBasicBeanDefinition(): void
    {
        $config = Config::create([]);
        $classLoader = new ClassLoader();
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new BeanDefinitionConfiguration());

        $container = $builder->build();

        // 通过类型获取 Bean
        $connection = $container->get(Connection::class);

        $this->assertInstanceOf(Connection::class, $connection);
        $this->assertSame('localhost', $connection->getHost());
        $this->assertSame(3306, $connection->getPort());
    }

    /**
     * 测试文档中的命名 Bean 示例.
     */
    public function testNamedBean(): void
    {
        $config = Config::create([]);
        $classLoader = new ClassLoader();
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new BeanDefinitionConfiguration());

        $container = $builder->build();

        // 通过名称获取 Bean
        $cache = $container->get('docRedisCache');

        $this->assertInstanceOf(CacheInterface::class, $cache);
        $this->assertInstanceOf(RedisCache::class, $cache);
    }

    /**
     * 测试文档中的 Configuration 类示例.
     */
    public function testConfigurationClass(): void
    {
        $config = Config::create([]);
        $classLoader = new ClassLoader();
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new DatabaseConfiguration());

        $container = $builder->build();

        $connection = $container->get(Connection::class);

        $this->assertInstanceOf(Connection::class, $connection);
        $this->assertSame('localhost', $connection->getHost());
        $this->assertSame(3306, $connection->getPort());
    }

    /**
     * 测试文档中的命名数据库连接示例.
     */
    public function testNamedDatabaseConnection(): void
    {
        $config = Config::create([]);
        $classLoader = new ClassLoader();
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new DatabaseConfiguration());

        $container = $builder->build();

        // 通过名称获取命名连接
        $connection = $container->get('db.connection');

        $this->assertInstanceOf(Connection::class, $connection);
        $this->assertSame('db.example.com', $connection->getHost());
        $this->assertSame(5432, $connection->getPort());
    }

    /**
     * 测试文档中的配置类依赖（dependsOn）示例.
     */
    public function testConfigurationDependsOn(): void
    {
        $config = Config::create([]);
        $classLoader = new ClassLoader();
        $builder = new ContainerBuilder($classLoader, $config);
        // CacheConfiguration dependsOn DatabaseConfiguration
        $builder->addConfiguration(new CacheConfiguration());

        $container = $builder->build();

        // CacheConfiguration 可以依赖 DatabaseConfiguration 的 Bean
        $cache = $container->get(CacheInterface::class);

        $this->assertInstanceOf(CacheInterface::class, $cache);
    }

    /**
     * 测试文档中的构造器注入示例.
     */
    public function testConstructorInjection(): void
    {
        $config = Config::create([]);
        $classLoader = new ClassLoader();
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new BeanDefinitionConfiguration());
        $builder->addConfiguration(new ServiceConfiguration());

        $container = $builder->build();

        $userService = $container->get(UserService::class);

        $this->assertInstanceOf(UserService::class, $userService);
    }

    /**
     * 测试文档中的 Bean 间依赖链示例.
     */
    public function testBeanDependencyChain(): void
    {
        $config = Config::create([]);
        $classLoader = new ClassLoader();
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new BeanDefinitionConfiguration());

        $container = $builder->build();

        // userService 依赖 userRepository，userRepository 依赖 connection
        $userRepository = $container->get(UserRepository::class);

        $this->assertInstanceOf(UserRepository::class, $userRepository);
        $this->assertInstanceOf(Connection::class, $userRepository->getConnection());
    }

    /**
     * 测试文档中的 Singleton 作用域（默认）示例.
     */
    public function testSingletonScope(): void
    {
        $config = Config::create([]);
        $classLoader = new ClassLoader();
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new DatabaseConfiguration());

        $container = $builder->build();

        // 默认单例：多次获取应该是同一个实例
        $connection1 = $container->get(Connection::class);
        $connection2 = $container->get(Connection::class);

        $this->assertSame($connection1, $connection2);
    }

    /**
     * 测试文档中的多实现 Bean 示例.
     */
    public function testMultipleImplementationBeans(): void
    {
        $config = Config::create([]);
        $classLoader = new ClassLoader();
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new CacheConfiguration());

        $container = $builder->build();

        // 获取不同名称的缓存实现
        $redisCache = $container->get('redisCacheBean');
        $memcachedCache = $container->get('memcachedCache');
        $defaultCache = $container->get(CacheInterface::class);

        $this->assertInstanceOf(RedisCache::class, $redisCache);
        $this->assertInstanceOf(MemcachedCache::class, $memcachedCache);
        $this->assertInstanceOf(CacheInterface::class, $defaultCache);
        $this->assertInstanceOf(RedisCache::class, $defaultCache);
    }

    /**
     * 测试文档中的 Bean 别名示例.
     */
    public function testBeanAlias(): void
    {
        $config = Config::create([]);
        $classLoader = new ClassLoader();
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new CacheConfiguration());

        $container = $builder->build();

        // 多个名称可以指向相同类型的 Bean
        $cacheByName = $container->get('cache');
        $cacheByAlias = $container->get('primaryCache');

        $this->assertInstanceOf(RedisCache::class, $cacheByName);
        $this->assertInstanceOf(RedisCache::class, $cacheByAlias);
        // 注：由于 #[Bean] 不能重复，这里创建的是不同实例
        // 在实际应用中可以使用 Reference 来实现别名
    }

    /**
     * 测试文档中的工厂 Bean 示例.
     */
    public function testFactoryBean(): void
    {
        $config = Config::create([]);
        $classLoader = new ClassLoader();
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new ClientConfiguration());

        $container = $builder->build();

        $factory = $container->get(HttpClientFactory::class);
        $apiClient = $container->get(MockHttpClient::class);

        $this->assertInstanceOf(HttpClientFactory::class, $factory);
        $this->assertInstanceOf(MockHttpClient::class, $apiClient);
        $this->assertSame('https://api.example.com', $apiClient->getBaseUri());
    }

    /**
     * 测试文档中的参数注入示例.
     */
    public function testParameterInjection(): void
    {
        $config = Config::create([]);
        $classLoader = new ClassLoader();
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new DatabaseConfiguration());
        $builder->addConfiguration(new ServiceConfiguration());

        $container = $builder->build();

        // 通过名称获取命名的数据库连接创建的 UserService
        $userService = $container->get('userServiceWithNamedConnection');

        $this->assertInstanceOf(UserService::class, $userService);
    }

    /**
     * 测试文档中的按类型获取 Bean 示例.
     */
    public function testGetBeanByType(): void
    {
        $config = Config::create([]);
        $classLoader = new ClassLoader();
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new BeanDefinitionConfiguration());

        $container = $builder->build();

        // 通过类型获取（推荐）
        $connection = $container->get(Connection::class);

        $this->assertInstanceOf(Connection::class, $connection);
    }

    /**
     * 测试文档中的按名称获取 Bean 示例.
     */
    public function testGetBeanByName(): void
    {
        $config = Config::create([]);
        $classLoader = new ClassLoader();
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new BeanDefinitionConfiguration());

        $container = $builder->build();

        // 通过名称获取
        $cache = $container->get('docRedisCache');

        $this->assertInstanceOf(CacheInterface::class, $cache);
        $this->assertInstanceOf(RedisCache::class, $cache);
    }

    /**
     * 测试使用接口类型作为返回类型.
     */
    public function testInterfaceReturnType(): void
    {
        $config = Config::create([]);
        $classLoader = new ClassLoader();
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new CacheConfiguration());

        $container = $builder->build();

        // Bean 返回类型是接口，可以获取到具体实现
        $cache = $container->get(CacheInterface::class);

        $this->assertInstanceOf(CacheInterface::class, $cache);
    }
}
