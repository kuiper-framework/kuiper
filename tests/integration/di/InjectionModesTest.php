<?php

declare(strict_types=1);

namespace kuiper\integration\di;

use Composer\Autoload\ClassLoader;
use kuiper\di\ComponentCollection;
use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;
use kuiper\integration\di\fixtures\injection_modes\ArrayCache;
use kuiper\integration\di\fixtures\injection_modes\CachedUserRepository;
use kuiper\integration\di\fixtures\injection_modes\CacheService;
use kuiper\integration\di\fixtures\injection_modes\Connection;
use kuiper\integration\di\fixtures\injection_modes\DatabaseUserRepository;
use kuiper\integration\di\fixtures\injection_modes\OrderService;
use kuiper\integration\di\fixtures\injection_modes\ProductRepository;
use kuiper\integration\di\fixtures\injection_modes\RepositoryConfiguration;
use kuiper\integration\di\fixtures\injection_modes\ServiceA;
use kuiper\integration\di\fixtures\injection_modes\ServiceB;
use kuiper\integration\di\fixtures\injection_modes\ServiceConfigurationWithParamInject;
use kuiper\integration\di\fixtures\injection_modes\ServiceWithDependencies;
use kuiper\integration\di\fixtures\injection_modes\UserController;
use kuiper\integration\di\fixtures\injection_modes\UserControllerWithInterface;
use kuiper\integration\di\fixtures\injection_modes\UserControllerWithPropertyInjection;
use kuiper\integration\di\fixtures\injection_modes\UserRepository;
use kuiper\integration\di\fixtures\injection_modes\UserRepositoryImpl;
use kuiper\integration\di\fixtures\injection_modes\UserRepositoryInterface;
use kuiper\integration\di\fixtures\injection_modes\UserService;
use kuiper\integration\di\fixtures\injection_modes\UserServiceWithAutowiring;
use kuiper\integration\di\fixtures\injection_modes\UserServiceWithOptionalDep;
use kuiper\integration\di\fixtures\injection_modes\UserServiceWithSetter;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * 验证依赖注入模式文档中代码示例的集成测试
 * 确保文档中的示例始终有效且与API保持一致.
 *
 * 来源文档: docs/modules/di/injection-modes.md
 */
class InjectionModesTest extends TestCase
{
    private ?ClassLoader $classLoader = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classLoader = new ClassLoader();
        // 清理 ComponentCollection 单例，避免测试间状态干扰
        ComponentCollection::clearInstance();
    }

    /**
     * 测试构造器注入 - 基本用法.
     */
    public function testConstructorInjection(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);

        // 注册示例组件
        $builder->addDefinitions([
            UserService::class => \DI\create(UserService::class),
            UserController::class => \DI\create(UserController::class)
                ->constructor(\DI\get(UserService::class)),
        ]);

        $container = $builder->build();

        // 验证可以从容器获取控制器并正确注入服务
        $controller = $container->get(UserController::class);
        $this->assertInstanceOf(UserController::class, $controller);
        $this->assertInstanceOf(UserService::class, $controller->getUserService());
    }

    /**
     * 测试构造器注入 - 多依赖注入.
     */
    public function testConstructorInjectionWithMultipleDependencies(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);

        $builder->addDefinitions([
            UserRepository::class => \DI\create(UserRepository::class),
            ProductRepository::class => \DI\create(ProductRepository::class),
            LoggerInterface::class => \DI\create(NullLogger::class),
            OrderService::class => \DI\create(OrderService::class)
                ->constructor(
                    \DI\get(UserRepository::class),
                    \DI\get(ProductRepository::class),
                    \DI\get(LoggerInterface::class)
                ),
        ]);

        $container = $builder->build();

        $orderService = $container->get(OrderService::class);
        $this->assertInstanceOf(OrderService::class, $orderService);
        // 验证所有依赖都正确注入
        $this->assertInstanceOf(UserRepository::class, $orderService->getUserRepository());
        $this->assertInstanceOf(ProductRepository::class, $orderService->getProductRepository());
        $this->assertInstanceOf(NullLogger::class, $orderService->getLogger());
    }

    /**
     * 测试 Setter 注入.
     */
    public function testSetterInjection(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->useAttributes(true);

        $builder->addDefinitions([
            LoggerInterface::class => \DI\create(NullLogger::class),
        ]);

        $container = $builder->build();

        $userService = $container->get(UserServiceWithSetter::class);
        $this->assertInstanceOf(UserServiceWithSetter::class, $userService);
        $this->assertInstanceOf(NullLogger::class, $userService->getLogger());
    }

    /**
     * 测试属性注入.
     */
    public function testPropertyInjection(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->useAttributes(true);

        $builder->addDefinitions([
            UserService::class => \DI\create(UserService::class),
            UserControllerWithPropertyInjection::class => \DI\autowire(UserControllerWithPropertyInjection::class),
        ]);

        $container = $builder->build();

        $controller = $container->get(UserControllerWithPropertyInjection::class);
        $this->assertInstanceOf(UserControllerWithPropertyInjection::class, $controller);
        // 验证属性注入成功
        $this->assertInstanceOf(UserService::class, $controller->getUserService());
    }

    /**
     * 测试命名注入.
     */
    public function testNamedInjection(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->useAttributes(true);

        $builder->addDefinitions([
            'redisCache' => \DI\create(ArrayCache::class),
            CacheService::class => \DI\autowire(CacheService::class),
        ]);

        $container = $builder->build();

        $cacheService = $container->get(CacheService::class);
        $this->assertInstanceOf(CacheService::class, $cacheService);
        // 验证命名注入成功
        $this->assertInstanceOf(ArrayCache::class, $cacheService->getCache());
    }

    /**
     * 测试 #[Inject] 属性 - 参数级注入.
     */
    public function testInjectAttributeParameterLevel(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->useAttributes(true);
        $builder->useAutowiring(false);

        // 定义所需的依赖（使用内联工厂函数避免类名解析问题）
        $builder->addDefinitions([
            'db.connection' => \DI\factory(function () {
                return new Connection();
            }),
            'cache.redis' => \DI\factory(function () {
                return new ArrayCache();
            }),
        ]);

        $builder->addConfiguration(new ServiceConfigurationWithParamInject());

        $container = $builder->build();

        $service = $container->get('configuredService');
        $this->assertInstanceOf(ServiceWithDependencies::class, $service);
        // 验证参数级注入成功
        $this->assertInstanceOf(Connection::class, $service->getConnection());
        $this->assertInstanceOf(ArrayCache::class, $service->getCache());
    }

    /**
     * 测试接口注入.
     */
    public function testInterfaceInjection(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);

        $builder->addDefinitions([
            UserRepositoryInterface::class => \DI\create(UserRepositoryImpl::class),
            UserControllerWithInterface::class => \DI\create(UserControllerWithInterface::class)
                ->constructor(\DI\get(UserRepositoryInterface::class)),
        ]);

        $container = $builder->build();

        $controller = $container->get(UserControllerWithInterface::class);
        $this->assertInstanceOf(UserControllerWithInterface::class, $controller);
        $this->assertInstanceOf(UserRepositoryInterface::class, $controller->getRepository());
    }

    /**
     * 测试多实现绑定.
     */
    public function testMultipleImplementationBinding(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->useAttributes(true);

        $builder->addConfiguration(new RepositoryConfiguration());

        $container = $builder->build();

        // 测试可以获取两个不同的实现
        $userRepo = $container->get('userRepository');
        $cachedRepo = $container->get('cachedUserRepository');

        $this->assertInstanceOf(UserRepositoryInterface::class, $userRepo);
        $this->assertInstanceOf(UserRepositoryInterface::class, $cachedRepo);
        // 验证是不同的实现类
        $this->assertInstanceOf(DatabaseUserRepository::class, $userRepo);
        $this->assertInstanceOf(CachedUserRepository::class, $cachedRepo);
    }

    /**
     * 测试自动装配.
     */
    public function testAutowiring(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->useAutowiring(true);

        $builder->addDefinitions([
            UserRepositoryInterface::class => \DI\create(UserRepositoryImpl::class),
            LoggerInterface::class => \DI\create(NullLogger::class),
        ]);

        $container = $builder->build();

        // 自动装配应该根据类型提示自动解析依赖
        $userService = $container->get(UserServiceWithAutowiring::class);
        $this->assertInstanceOf(UserServiceWithAutowiring::class, $userService);
        // 验证依赖正确注入
        $this->assertInstanceOf(UserRepositoryImpl::class, $userService->getRepository());
        $this->assertInstanceOf(NullLogger::class, $userService->getLogger());
    }

    /**
     * 测试可选依赖.
     */
    public function testOptionalDependency(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->useAutowiring(true);

        $builder->addDefinitions([
            UserRepositoryInterface::class => \DI\create(UserRepositoryImpl::class),
        ]);

        $container = $builder->build();

        // 不注册 LoggerInterface，验证可选依赖正常工作
        $userService = $container->get(UserServiceWithOptionalDep::class);
        $this->assertInstanceOf(UserServiceWithOptionalDep::class, $userService);
        // 验证必需依赖正确注入，可选依赖为 null
        $this->assertInstanceOf(UserRepositoryImpl::class, $userService->getRepository());
        $this->assertNull($userService->getLogger());
    }

    /**
     * 测试延迟注入 - 使用 ContainerInterface.
     */
    public function testLazyInjectionWithContainer(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);

        $builder->addDefinitions([
            ServiceA::class => \DI\create(ServiceA::class)
                ->constructor(\DI\get(ContainerInterface::class)),
            ServiceB::class => \DI\create(ServiceB::class),
        ]);

        $container = $builder->build();

        $serviceA = $container->get(ServiceA::class);
        $this->assertInstanceOf(ServiceA::class, $serviceA);
        // 验证延迟注入：通过 ContainerInterface 获取 ServiceB
        $serviceB = $serviceA->getB();
        $this->assertInstanceOf(ServiceB::class, $serviceB);
    }
}
