<?php

declare(strict_types=1);

namespace kuiper\integration\di;

use Composer\Autoload\ClassLoader;
use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;
use kuiper\integration\di\fixtures\CacheInterface;
use kuiper\integration\di\fixtures\Connection;
use kuiper\integration\di\fixtures\Logger;
use kuiper\integration\di\fixtures\OrderService;
use kuiper\integration\di\fixtures\TestAppConfiguration;
use kuiper\integration\di\fixtures\User;
use kuiper\integration\di\fixtures\UserController;
use kuiper\integration\di\fixtures\UserService;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

class IndexTest extends TestCase
{
    private ?ClassLoader $classLoader = null;

    private ?LoggerInterface $logger = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classLoader = new ClassLoader();
        $this->classLoader->addPsr4('kuiper\\integration\\di\\fixtures\\', __DIR__.'/fixtures/');
        $logger = new \Monolog\Logger('test');
        $logger->pushHandler(new \Monolog\Handler\ErrorLogHandler(level: \Monolog\Logger::DEBUG));
        $this->logger = $logger;
    }

    public function testServiceAnnotationBasic(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->useAttributes(true);
        $builder->componentScan(['kuiper\integration\di\fixtures']);
        $container = $builder->build();
        $userService = $container->get(UserService::class);
        $this->assertInstanceOf(UserService::class, $userService);
    }

    public function testServiceAnnotationWithValue(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->useAttributes(true);
        $builder->setComponentScanLogger($this->logger);
        $builder->componentScan(['kuiper\integration\di\fixtures']);
        $container = $builder->build();
        $orderService = $container->get(OrderService::class);
        $this->assertInstanceOf(OrderService::class, $orderService);
        $orderServiceByName = $container->get('orderService');
        $this->assertInstanceOf(OrderService::class, $orderServiceByName);
        $this->assertSame($orderService, $orderServiceByName);
    }

    public function testComponentAnnotation(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->useAttributes(true);
        $builder->componentScan(['kuiper\integration\di\fixtures']);
        $container = $builder->build();
        $logger = $container->get(Logger::class);
        $this->assertInstanceOf(Logger::class, $logger);
    }

    public function testConfigurationAndBean(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->useAttributes(true);
        $builder->addConfiguration(new TestAppConfiguration());
        $container = $builder->build();
        $connection = $container->get(Connection::class);
        $this->assertInstanceOf(Connection::class, $connection);
        $cache = $container->get('cache');
        $this->assertInstanceOf(CacheInterface::class, $cache);
    }

    public function testConstructorInjection(): void
    {
        $config = Config::create(['application' => ['name' => 'test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->useAttributes(true);
        $builder->useAutowiring(true);

        // 显式定义依赖关系（类似 InjectionModesTest 的做法）
        $builder->addDefinitions([
            UserService::class => \DI\create(UserService::class),
            UserController::class => \DI\create(UserController::class)
                ->constructor(\DI\get(UserService::class)),
        ]);

        $container = $builder->build();
        $userController = $container->get(UserController::class);
        $this->assertInstanceOf(UserController::class, $userController);

        // 验证依赖已正确注入
        $user = $userController->create('Test User');
        $this->assertInstanceOf(User::class, $user);
        $this->assertSame('Test User', $user->getName());
    }

    public function testContainerBuilderComplete(): void
    {
        $config = Config::create(['application' => ['name' => 'di-doc-test']]);
        $builder = new ContainerBuilder($this->classLoader, $config);
        $builder->useAttributes(true);
        $builder->componentScan(['kuiper\integration\di\fixtures']);
        $builder->addConfiguration(new TestAppConfiguration());
        $container = $builder->build();
        $this->assertInstanceOf(ContainerInterface::class, $container);
    }
}
