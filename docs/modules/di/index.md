# 依赖注入 (DI) 模块

## 概述

Kuiper 框架的依赖注入（Dependency Injection，DI）模块基于 [PHP-DI](https://php-di.org/) 实现，提供了强大而灵活的依赖管理功能。通过使用 PHP 8 的 Attribute（属性）语法，开发者可以以声明式的方式配置组件和服务，享受类似 Spring Boot 的开发体验。

## 核心特性

### 属性驱动配置

Kuiper DI 模块充分利用 PHP 8 的 Attribute 特性，提供了以下核心属性：

- **#[Component]**：标记通用组件，自动注册到容器
- **#[Service]**：标记业务服务层组件，语义更清晰（推荐用于 Service 类）
- **#[Configuration]**：标记配置类，包含 Bean 定义
- **#[Bean]**：在配置类的方法上定义 Bean
- **#[Inject]**：显式指定依赖注入（来自 PHP-DI，类名是 `DI\Attribute\Inject`，不是 Kuiper 自带）

### 自动组件扫描

框架支持自动组件扫描功能，可以自动发现并注册指定命名空间下的所有带 `#[Component]` 注解的类
（`#[Service]` 等子类同样会被扫描到）。这大大简化了配置工作，无需手动注册每个组件。

### 灵活的依赖注入模式

支持多种依赖注入模式：

- **构造器注入**：通过构造函数参数注入依赖
- **Setter 注入**：通过 setter 方法注入依赖
- **属性注入**：直接注入到类属性
- **Bean 注入**：通过配置类的 Bean 方法定义依赖关系

### Bean 定义与管理

类似于 Spring 的 Bean 概念，Kuiper 支持通过配置类中的 `#[Bean]` 方法来定义和配置复杂的服务对象。

### 循环依赖检测

内置循环依赖检测机制，在配置类之间存在循环依赖时会及时抛出异常，避免运行时问题。

## 快速开始

### 基本组件定义

推荐使用 `#[Service]` 注解标记业务服务类（它等同于 `#[Component]`，但语义更清晰）：

```php
use kuiper\di\attribute\Service;

#[Service]
class UserService
{
    public function createUser(string $name): User
    {
        return new User($name);
    }
}

// 或使用 value 参数指定 Bean 名称
#[Service('orderService')]
class OrderService
{
    public function createOrder(array $items): Order
    {
        return new Order($items);
    }
}
```

也可以使用通用的 `#[Component]` 注解：

```php
use kuiper\di\attribute\Component;

#[Component]
class Logger
{
    public function log(string $message): void
    {
        // 记录日志
    }
}
```

### 使用配置类和 Bean

```php

#[Configuration]
class AppConfiguration
{
    #[Bean]
    public function databaseConnection(): Connection
    {
        return new Connection('localhost', 3306);
    }

    #[Bean('cache')]
    public function redisCache(): CacheInterface
    {
        return new RedisCache('redis://localhost');
    }
}
```

### 依赖注入

```php
use kuiper\di\attribute\Component;

#[Component]
class UserController
{
    public function __construct(
        private readonly UserService $userService
    ) {
    }

    public function create(string $name): User
    {
        return $this->userService->createUser($name);
    }
}
```

## 容器配置

### 配置文件结构

在 `src/container.php` 中配置容器：

```php
return [
    'component_scan' => [
        'App\\',  // 扫描组件的命名空间
    ],
    'configuration' => [
        AppConfiguration::class,  // 加载配置类
    ],
];
```

### 容器构建

```php
use kuiper\di\ContainerBuilder;

$builder = new ContainerBuilder($classLoader, $config);
$builder->componentScan(['App\\']);
$builder->addConfiguration(new AppConfiguration());

$container = $builder->build();
```

## 模块文档

本模块包含以下详细文档：

- **[容器配置](./container-config.md)**：详细说明如何配置和使用容器
- **[组件扫描](./component-scan.md)**：了解自动组件扫描的配置和使用
- **[Bean 定义](./bean-definition.md)**：深入学习 Bean 定义和管理
- **[依赖注入模式](./injection-modes.md)**：探索各种依赖注入方式
- **[高级特性](./advanced.md)**：掌握循环依赖处理、配置依赖等高级功能
- **[测试指南](./testing.md)**：学习如何测试 DI 配置和组件

## 技术实现

Kuiper DI 模块的核心组件：

- **ContainerBuilder**：容器构建器，负责配置和构建容器
- **ComponentScanner**：组件扫描器，自动发现和注册组件
- **ConfigurationDefinitionLoader**：配置定义加载器，处理 `#[Bean]` 注解
- **BeanAwareAutowiring**：Bean 感知的自动装配机制
- **ComponentCollection**：组件集合，管理所有注册的组件

## 设计理念

Kuiper DI 模块遵循以下设计原则：

1. **约定优于配置**：通过合理的默认值减少配置工作量
2. **声明式编程**：使用 Attribute 声明组件和依赖关系
3. **松耦合**：通过接口和依赖注入实现组件间的松耦合
4. **可测试性**：支持依赖注入，便于单元测试和集成测试
5. **性能优化**：支持代理缓存和延迟加载

## 相关资源

- [PHP-DI 官方文档](https://php-di.org/)
- [PHP 8 Attribute 文档](https://www.php.net/manual/zh/language.attributes.php)
- [依赖注入模式](https://en.wikipedia.org/wiki/Dependency_injection)

## 最佳实践

1. **使用接口编程**：依赖接口而非具体实现，提高灵活性
2. **合理使用作用域**：根据组件特性选择合适的作用域
3. **避免过度使用属性注入**：优先使用构造器注入，提高依赖可见性
4. **组织配置类**：按功能模块划分配置类，提高可维护性
5. **编写可测试的代码**：通过依赖注入使组件易于测试

## 版本要求

- PHP 8.1+
- Composer 包：`php-di/php-di`

## 下一步

建议按以下顺序学习 DI 模块：

1. 阅读 [容器配置](./container-config.md) 了解基本配置
2. 学习 [组件扫描](./component-scan.md) 掌握自动发现功能
3. 研究 [Bean 定义](./bean-definition.md) 理解复杂依赖管理
4. 探索 [依赖注入模式](./injection-modes.md) 选择合适的注入方式
5. 了解 作用域管理 优化组件生命周期