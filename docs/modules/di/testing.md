# 测试指南

## 概述

测试 DI 配置和组件是确保应用稳定性的重要环节。Kuiper DI 模块提供了多种测试方式，包括单元测试、集成测试和 Mock 对象注入。

## 测试基础

### 测试类设置

```php
use kuiper\TestCase;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;

class UserServiceTest extends PHPUnitTestCase
{
    private UserService $userService;

    protected function setUp(): void
    {
        // 测试初始化
        parent::setUp();
    }
}
```

### 使用容器测试

```php
use kuiper\di\ContainerBuilder;
use kuiper\di\ComponentCollection;

class ContainerTest extends PHPUnitTestCase
{
    private ContainerInterface $container;

    protected function setUp(): void
    {
        $classLoader = require 'vendor/autoload.php';
        $config = $this->createMock(ConfigInterface::class);

        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new TestConfiguration());

        $this->container = $builder->build();
    }
}
```

## 单元测试

### 测试组件属性

```php

class AttributeTest extends PHPUnitTestCase
{
    public function testComponentAttribute(): void
    {
        $attribute = new Component();
        $this->assertInstanceOf(Component::class, $attribute);
        $this->assertNull($attribute->value);
    }

    public function testComponentAttributeWithValue(): void
    {
        $attribute = new Component('myComponent');
        $this->assertSame('myComponent', $attribute->value);
    }

    public function testBeanAttribute(): void
    {
        $attribute = new Bean();
        $this->assertNull($attribute->getName());
    }

    public function testBeanAttributeWithName(): void
    {
        $attribute = new Bean('customBean');
        $this->assertSame('customBean', $attribute->getName());
    }

    public function testConfigurationAttribute(): void
    {
        $attribute = new Configuration();
        $this->assertInstanceOf(Component::class, $attribute);
        $this->assertSame([], $attribute->getDependsOn());
    }

    public function testConfigurationWithDependsOn(): void
    {
        $dependsOn = [DatabaseConfiguration::class, CacheConfiguration::class];
        $attribute = new Configuration($dependsOn);
        $this->assertSame($dependsOn, $attribute->getDependsOn());
    }
}
```

### 测试配置类

```php
class ConfigurationTest extends PHPUnitTestCase
{
    public function testConfigurationGetDependsOn(): void
    {
        $dependsOn = ['Config1', 'Config2'];
        $attribute = new Configuration($dependsOn);

        $this->assertSame($dependsOn, $attribute->getDependsOn());
        $this->assertIsArray($attribute->getDependsOn());
    }

    public function testConfigurationDependsOnIsReadonly(): void
    {
        $dependsOn = ['Config1'];
        $attribute = new Configuration($dependsOn);

        $reflectionClass = new \ReflectionClass($attribute);
        $property = $reflectionClass->getProperty('dependsOn');
        $this->assertTrue($property->isReadOnly());
    }
}
```

### 测试组件扫描

```php
use kuiper\di\ComponentScanner;
use kuiper\di\ComponentCollection;
use kuiper\di\attribute\Component;

class ComponentScannerTest extends PHPUnitTestCase
{
    public function testComponentScan(): void
    {
        $classLoader = require 'vendor/autoload.php';
        $scanner = new ComponentScanner($classLoader, new ComponentCollection());

        $scanner->scan();

        $components = ComponentCollection::getComponents(Component::class);
        $this->assertNotEmpty($components);
    }

    public function testComponentScanExclude(): void
    {
        $classLoader = require 'vendor/autoload.php';
        // 排除命名空间在构造时传入（构造参数第 5 项为 excludedNamespaces）
        $scanner = new ComponentScanner(
            $classLoader,
            new ComponentCollection(),
            null,
            null,
            ['App\\Tests\\fixtures'],
            ['App\\Tests\\fixtures\\exclude']
        );

        $scanner->scan();

        $components = ComponentCollection::getComponents(Component::class);
        $this->assertCount(2, $components); // 排除后的数量
    }
}
```

## 集成测试

### 测试容器构建

```php
use kuiper\di\ContainerBuilder;

class ContainerBuilderTest extends PHPUnitTestCase
{
    public function testBuildContainer(): void
    {
        $classLoader = require 'vendor/autoload.php';
        $config = $this->createMock(ConfigInterface::class);

        $builder = new ContainerBuilder($classLoader, $config);
        $container = $builder->build();

        $this->assertInstanceOf(ContainerInterface::class, $container);
    }

    public function testUseAutowiring(): void
    {
        $classLoader = require 'vendor/autoload.php';
        $config = $this->createMock(ConfigInterface::class);

        $builder = new ContainerBuilder($classLoader, $config);
        $builder->useAutowiring(true);

        $container = $builder->build();

        $this->assertInstanceOf(ContainerInterface::class, $container);
    }

    public function testWriteProxiesToFile(): void
    {
        $classLoader = require 'vendor/autoload.php';
        $config = $this->createMock(ConfigInterface::class);

        $builder = new ContainerBuilder($classLoader, $config);
        $builder->writeProxiesToFile(true, 'tmp/test-proxies');

        $container = $builder->build();

        $this->assertInstanceOf(ContainerInterface::class, $container);
    }
}
```

### 测试 Bean 定义

```php
use kuiper\di\ConfigurationDefinitionLoader;

class BeanDefinitionTest extends PHPUnitTestCase
{
    public function testGetBeanDefinitions(): void
    {
        $configuration = new TestConfiguration();
        $loader = new ConfigurationDefinitionLoader();

        $definitions = $loader->getDefinitions($configuration);

        $this->assertArrayHasKey('testBean', $definitions);
    }

    public function testBeanWithDependency(): void
    {
        $configuration = new TestConfiguration();
        $loader = new ConfigurationDefinitionLoader();

        $definitions = $loader->getDefinitions($configuration);

        $this->assertArrayHasKey('dependentBean', $definitions);
    }
}

#[Configuration]
class TestConfiguration
{
    #[Bean]
    public function testBean(): stdClass
    {
        return new stdClass();
    }

    #[Bean]
    public function dependentBean(stdClass $testBean): stdClass
    {
        $obj = new stdClass();
        $obj->dependency = $testBean;
        return $obj;
    }
}
```

## Mock 对象注入

### 使用 PHPUnit Mock

```php
class ServiceTest extends PHPUnitTestCase
{
    public function testServiceWithMockDependency(): void
    {
        // 创建 Mock 依赖
        $repository = $this->createMock(UserRepositoryInterface::class);
        $repository->expects($this->once())
                   ->method('find')
                   ->with(1)
                   ->willReturn(new User('John'));

        // 创建服务并注入 Mock
        $service = new UserService($repository);

        // 测试
        $user = $service->getUser(1);
        $this->assertSame('John', $user->getName());
    }
}
```

### 使用容器注入 Mock

```php
class ServiceWithContainerTest extends PHPUnitTestCase
{
    private ContainerInterface $container;

    protected function setUp(): void
    {
        $classLoader = require 'vendor/autoload.php';
        $config = $this->createMock(ConfigInterface::class);

        $builder = new ContainerBuilder($classLoader, $config);

        // 添加 Mock 定义
        $repository = $this->createMock(UserRepositoryInterface::class);
        $builder->addDefinitions([
            UserRepositoryInterface::class => $repository,
        ]);

        $this->container = $builder->build();
    }

    public function testServiceWithMockedRepository(): void
    {
        $service = $this->container->get(UserService::class);

        // 测试逻辑
    }
}
```

### 使用测试替身

```php
class InMemoryUserRepository implements UserRepositoryInterface
{
    private array $users = [];

    public function find(int $id): ?User
    {
        return $this->users[$id] ?? null;
    }

    public function save(User $user): void
    {
        $this->users[$user->getId()] = $user;
    }
}

class RepositoryTest extends PHPUnitTestCase
{
    public function testUserServiceWithInMemoryRepository(): void
    {
        $repository = new InMemoryUserRepository();
        $service = new UserService($repository);

        $user = $service->createUser('Jane');
        $this->assertSame('Jane', $user->getName());

        $found = $repository->find($user->getId());
        $this->assertSame('Jane', $found->getName());
    }
}
```

## 测试配置

### 测试配置文件

```php
class ConfigurationFileTest extends PHPUnitTestCase
{
    public function testContainerConfiguration(): void
    {
        $containerConfig = require 'src/container.php';

        $this->assertIsArray($containerConfig);
        $this->assertArrayHasKey('component_scan', $containerConfig);
        $this->assertArrayHasKey('configuration', $containerConfig);
    }

    public function testComponentScanNamespaces(): void
    {
        $containerConfig = require 'src/container.php';

        $this->assertIsArray($containerConfig['component_scan']);
        $this->assertContains('App\\attributes', $containerConfig['component_scan']);
    }

    public function testConfigurationClasses(): void
    {
        $containerConfig = require 'src/container.php';

        $this->assertIsArray($containerConfig['configuration']);
        foreach ($containerConfig['configuration'] as $class) {
            $this->assertTrue(class_exists($class));
        }
    }
}
```

### 测试环境配置

> `ConfigInterface` 没有 `isProduction()` 之类的方法，环境判断请用 `getString('application.env')` 读取后自行比较。

```php
use kuiper\helper\Config;
use kuiper\helper\ConfigInterface;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;

class EnvironmentConfigurationTest extends PHPUnitTestCase
{
    public function testDevelopmentConfiguration(): void
    {
        $_ENV['APP_ENV'] = 'dev';

        $config = $this->createConfiguration();
        $this->assertSame('dev', $config->getString('application.env'));
    }

    public function testProductionConfiguration(): void
    {
        $_ENV['APP_ENV'] = 'production';

        $config = $this->createConfiguration();
        $this->assertSame('production', $config->getString('application.env'));
    }

    private function createConfiguration(): ConfigInterface
    {
        // 模拟 Runtime 加载后的配置结构
        return Config::create([
            'application' => ['env' => $_ENV['APP_ENV'] ?? 'dev'],
        ]);
    }
}
```

## 测试最佳实践

### 1. 隔离测试

```php
class IsolatedServiceTest extends PHPUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // 每个测试都有干净的容器（重置单例）
        ComponentCollection::clearInstance();
    }

    protected function tearDown(): void
    {
        // 清理（重置单例）
        ComponentCollection::clearInstance();
        parent::tearDown();
    }
}
```

### 2. 使用测试 Fixtures

```php
// tests/fixtures/TestConfiguration.php
#[Configuration]
class TestConfiguration
{
    #[Bean('testCache')]
    public function cache(): CacheInterface
    {
        return new ArrayCache();
    }
}

// 测试中使用
class ServiceWithFixturesTest extends PHPUnitTestCase
{
    protected function setUp(): void
    {
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration(new TestConfiguration());
        $this->container = $builder->build();
    }
}
```

### 3. 测试覆盖率

```php
/**
 * @covers \App\Service\UserService
 * @covers \App\Repository\UserRepository
 */
class UserServiceCoverageTest extends PHPUnitTestCase
{
    public function testCreateUser(): void
    {
        // 测试用户创建
    }

    public function testFindUser(): void
    {
        // 测试用户查找
    }

    public function testUpdateUser(): void
    {
        // 测试用户更新
    }
}
```

### 4. 数据提供者

```php
class InjectionModeTest extends PHPUnitTestCase
{
    /**
     * @dataProvider injectionProvider
     */
    public function testInjection(string $mode, bool $expected): void
    {
        $result = $this->testInjectionMode($mode);
        $this->assertSame($expected, $result);
    }

    public static function injectionProvider(): array
    {
        return [
            'constructor' => ['constructor', true],
            'setter' => ['setter', true],
            'property' => ['property', false],
        ];
    }
}
```

## 调试测试

### 查看容器状态

```php
class ContainerDebugTest extends PHPUnitTestCase
{
    public function testDebugContainer(): void
    {
        $container = $this->createContainer();

        // 列出所有已知条目
        $entries = $container->getKnownEntryNames();
        foreach ($entries as $entry) {
            echo "Entry: $entry\n";
        }
    }
}
```

### 追踪依赖注入

```php
class DependencyTraceTest extends PHPUnitTestCase
{
    public function testTraceDependencyCreation(): void
    {
        $configuration = new class {
            #[Bean]
            public function serviceA(): ServiceA
            {
                echo "Creating ServiceA\n";
                return new ServiceA();
            }

            #[Bean]
            public function serviceB(ServiceA $serviceA): ServiceB
            {
                echo "Creating ServiceB\n";
                return new ServiceB($serviceA);
            }
        };

        // 执行并观察输出
        $loader = new ConfigurationDefinitionLoader();
        $definitions = $loader->getDefinitions($configuration);
    }
}
```

## 性能测试

### 测试容器构建性能

```php
class PerformanceTest extends PHPUnitTestCase
{
    public function testContainerBuildTime(): void
    {
        $start = microtime(true);

        $container = $this->buildContainer();

        $duration = microtime(true) - $start;
        $this->assertLessThan(0.1, $duration); // 应该在 100ms 内完成
    }

    public function testServiceRetrievalPerformance(): void
    {
        $container = $this->buildContainer();

        $start = microtime(true);
        for ($i = 0; $i < 1000; $i++) {
            $container->get(UserService::class);
        }
        $duration = microtime(true) - $start;

        $this->assertLessThan(0.01, $duration); // 1000 次获取应该在 10ms 内
    }
}
```

## 测试异常

### 测试循环依赖

```php
class CircularDependencyTest extends PHPUnitTestCase
{
    public function testCircularDependencyDetection(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Circular dependency');

        $configA = new #[Configuration(dependsOn: [ConfigB::class])] class {};
        $configB = new #[Configuration(dependsOn: [ConfigA::class])] class {};

        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addConfiguration($configA);
        $builder->addConfiguration($configB);

        $builder->build();
    }
}
```

### 测试未找到的依赖

```php
class MissingDependencyTest extends PHPUnitTestCase
{
    public function testServiceNotFound(): void
    {
        $this->expectException(\DI\NotFoundException::class);

        $container = $this->createContainer();
        $container->get('NonExistentService');
    }
}
```

## 相关文档

- [容器配置](./container-config.md)：了解容器配置选项
- [组件扫描](./component-scan.md)：学习组件扫描机制
- [Bean 定义](./bean-definition.md)：掌握 Bean 定义和管理
- [高级特性](./advanced.md)：探索更多高级功能

## 参考资料

- [PHPUnit 文档](https://phpunit.de/)
- [Mock 对象最佳实践](https://phpunit.de/manual/current/en/test-doubles.html)
- [测试驱动开发](https://en.wikipedia.org/wiki/Test-driven_development)
