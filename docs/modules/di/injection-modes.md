# 依赖注入模式

## 概述

Kuiper DI 模块支持多种依赖注入模式，开发者可以根据具体场景选择最合适的注入方式。本节详细介绍各种注入模式的用法和最佳实践。

## 构造器注入

构造器注入是最推荐的注入方式，通过构造函数参数注入依赖。

### 基本用法

```php
use kuiper\di\attribute\Component;

#[Component]
class UserController
{
    public function __construct(
        private readonly UserService $userService
    ) {
    }

    public function show(int $id): User
    {
        return $this->userService->find($id);
    }
}
```

### 多依赖注入

```php
use kuiper\di\attribute\Service;
#[Service]
class OrderService
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly ProductRepository $productRepository,
        private readonly LoggerInterface $logger
    ) {
    }
}
```

### 优点

- **不可变性**：依赖设为 readonly，确保对象创建后不被修改
- **必需依赖明确**：构造函数参数表明对象创建所需的所有依赖
- **易于测试**：测试时可以轻松传入 mock 对象
- **IDE 友好**：IDE 可以自动识别和补全类型

### 使用场景

- 依赖是对象正常工作所必需的
- 依赖在对象生命周期内不变
- 需要保证对象完全初始化后才可用

## Setter 注入

通过 setter 方法注入依赖，适用于可选依赖。

```php
use kuiper\di\attribute\Service;
use DI\Attribute\Inject;

#[Service]
class UserService
{
    private LoggerInterface $logger;

    #[Inject]
    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }
}
```

### 优点

- **灵活性**：依赖可以随时更改
- **可选依赖**：适用于非必需的依赖
- **延迟注入**：可以在对象创建后再注入依赖

### 使用场景

- 依赖是可选的
- 依赖可能在运行时更换
- 需要提供默认值

## 属性注入

直接注入到类属性，最简洁但不推荐用于生产代码。

### 基本用法

```php
use kuiper\di\attribute\Component;
use DI\Attribute\Inject;

#[Component]
class UserController
{
    #[Inject]
    private UserService $userService;
}
```

### 命名注入

```php
use kuiper\di\attribute\Service;
#[Service]
class CacheService
{
    #[Inject(name: 'redisCache')]
    private CacheInterface $cache;
}
```

### 优点

- **简洁**：代码最少
- **快速**：适合快速原型开发

### 缺点

- **可测试性差**：难以在测试中注入 mock 对象
- **不可变性差**：属性可能被意外修改
- **IDE 支持**：某些 IDE 可能无法正确识别

### 使用场景

- 快速原型开发
- 不需要单元测试的代码
- 与框架集成的特定场景

## #[Inject] 属性

`#[Inject]` 属性提供了更细粒度的依赖注入控制。

### 方法级注入

```php
use DI\Attribute\Inject;

#[Configuration]
class ServiceConfiguration
{
    #[Bean]
    #[Inject(['connection' => 'db.connection'])]
    public function userService(Connection $connection): UserService
    {
        return new UserService($connection);
    }
}
```

### 参数级注入

```php
#[Configuration]
class ServiceConfiguration
{
    #[Bean]
    public function service(
        #[Inject('db.connection')] Connection $connection,
        #[Inject('cache.redis')] CacheInterface $cache
    ): Service
    {
        return new Service($connection, $cache);
    }
}
```

### 构造器注入

```php
use kuiper\di\attribute\Service;
use DI\Attribute\Inject;

#[Service]
class UserService
{
    public function __construct(
        #[Inject('db.connection')] private readonly Connection $connection
    ) {
    }
}
```

## 接口注入

通过接口类型注入，提高代码灵活性。

### 基本用法

```php
use kuiper\di\attribute\Service;
use kuiper\di\attribute\Component;
// 接口
interface UserRepositoryInterface
{
    public function find(int $id): ?User;
}

// 实现
#[Service]
class UserRepository implements UserRepositoryInterface
{
    public function find(int $id): ?User
    {
        // ...
    }
}

// 使用
#[Component]
class UserController
{
    public function __construct(
        private readonly UserRepositoryInterface $userRepository  // 注入接口
    ) {
    }
}
```

### 多实现绑定

当一个接口有多个实现类时，需要通过 Bean 名称来区分和选择具体注入哪个实现。

**问题场景**：假设 `UserRepositoryInterface` 有数据库访问、缓存包装、远程服务等多种实现。

**解决方案**：使用 `#[Bean('name')]` 为每个实现指定唯一的 Bean 名称：

```php
#[Configuration]
class RepositoryConfiguration
{
    // 主实现：数据库访问
    #[Bean('userRepository')]
    public function userRepository(): UserRepositoryInterface
    {
        return new DatabaseUserRepository();
    }

    // 缓存包装实现：依赖主实现（装饰器模式）
    #[Bean('cachedUserRepository')]
    public function cachedUserRepository(
        #[Inject('userRepository')] UserRepositoryInterface $repository
    ): UserRepositoryInterface {
        return new CachedUserRepository($repository);
    }
}
```

**使用时的选择**：

```php
use kuiper\di\attribute\Component;
#[Component]
class UserController
{
    // 注入数据库实现
    public function __construct(
        #[Inject('userRepository')] private readonly UserRepositoryInterface $repository
    ) {}
}

#[Component]
class CachedUserController
{
    // 注入缓存包装实现
    public function __construct(
        #[Inject('cachedUserRepository')] private readonly UserRepositoryInterface $repository
    ) {}
}
```

**核心要点**：
- 接口单一，实现多样：一个接口对应多个实现类
- Bean 名称区分：通过 `#[Bean('name')]` 为每个实现命名
- 注入时指定名称：使用 `#[Inject('name')]` 选择具体实现
- 实现间可依赖：一个实现可以注入另一个实现（如装饰器模式）

**典型应用场景**：
1. **装饰器模式**：`CachedUserRepository` 包装 `DatabaseUserRepository`
2. **策略模式**：不同场景使用不同算法实现
3. **多数据源**：主库/从库切换
4. **AOP 代理**：为原实现添加横切关注点

## 自动装配

PHP-DI 的自动装配功能可以根据类型提示自动解析依赖。

### 启用自动装配

```php
$builder->useAutowiring(true);
```

### 类型提示自动解析

```php
use kuiper\di\attribute\Service;
#[Service]
class UserService
{
    public function __construct(
        private readonly UserRepositoryInterface $repository,  // 自动解析
        private readonly LoggerInterface $logger               // 自动解析
    ) {
    }
}
```

### 可选依赖

```php
use kuiper\di\attribute\Service;
#[Service]
class UserService
{
    public function __construct(
        private readonly UserRepositoryInterface $repository,
        private readonly ?LoggerInterface $logger = null  // 可选依赖
    ) {
    }
}
```

## 延迟注入

使用 `DI\get()` 实现延迟注入，避免循环依赖。

### 基本用法

直接依赖会形成环 `CircularA -> CircularB -> CircularA`：

```php
use kuiper\di\attribute\Component;

#[Component]
class CircularA
{
    public function __construct(
        private readonly CircularB $circularB  // 直接依赖
    ) {
    }
}
```

改用容器做延迟解析即可打断这个环：

```php
use kuiper\di\attribute\Component;
use Psr\Container\ContainerInterface;

// 使用延迟注入避免循环依赖
#[Component]
class CircularA
{
    public function __construct(
        private readonly ContainerInterface $container
    ) {
    }

    public function getB(): CircularB
    {
        return $this->container->get(CircularB::class);
    }
}
```

### 定义中使用延迟注入

```php
use function DI\get;

$builder->addDefinitions([
    CircularA::class => DI\create(CircularA::class)
        ->constructor(DI\get(CircularB::class)),
]);
```

## 注入模式选择

### 决策树

```text
是否需要依赖？
├─ 是 → 依赖是否可选？
│       ├─ 否 → 使用构造器注入
│       └─ 是 → 使用 Setter 注入或提供默认值
└─ 否 → 不注入
```

### 推荐做法

1. **必需依赖**：构造器注入
2. **可选依赖**：Setter 注入
3. **简单场景**：属性注入（仅限原型）
4. **复杂配置**：Bean 定义 + 构造器注入

## 循环依赖处理

### 识别循环依赖

```text
A → B → C → A  (循环依赖)
```

### 解决方案

#### 1. 重构设计（推荐）

```php
// 重构前
class A { public function __construct(private B $b) {} }
class B { public function __construct(private C $c) {} }
class C { public function __construct(private A $a) {} }

// 重构后：引入中间抽象
class A { public function __construct(private B $b) {} }
class B { public function __construct(private EventDispatcher $dispatcher) {} }
class C { public function __construct(private A $a) {} }
```

#### 2. 使用延迟注入

```php
class A
{
    private ?B $b = null;

    public function setB(B $b): void
    {
        $this->b = $b;
    }
}

class B
{
    public function __construct(private A $a)
    {
    }
}
```

#### 3. 使用 Setter 注入

```php
class A
{
    private ?B $b = null;

    #[Inject]
    public function setB(B $b): void
    {
        $this->b = $b;
    }
}
```

## 性能考虑

### 单例模式

```php
use kuiper\di\attribute\Service;
#[Service]
class HeavyService
{
    // 单例，只创建一次
}
```

### 工厂定义

> **注意**：`DI\factory()` 定义的条目**同样是容器级单例**——两次 `get()` 返回
> 同一实例（实测验证）。框架没有原型（prototype）作用域；若每次获取都需要
> 新实例，请直接在使用处实例化，或让工厂方法每次调用时 `new`（在 Bean
> 方法内部）。

```php
use DI\factory;

$builder->addDefinitions([
    'requestFactory' => factory(function () {
        return new \App\http\RequestFactory();
    }),
]);
```

### 延迟加载

```php
use DI\get;

$builder->addDefinitions([
    HeavyService::class => DI\create(HeavyService::class)
        ->lazy(),  // 延迟初始化
]);
```

## 最佳实践

### 1. 优先使用构造器注入

```php
use kuiper\di\attribute\Service;
// 推荐
#[Service]
class UserService
{
    public function __construct(
        private readonly UserRepositoryInterface $repository
    ) {
    }
}

// 不推荐
#[Service]
class UserService
{
    #[Inject]
    private UserRepositoryInterface $repository;
}
```

### 2. 使用接口

```php
// 推荐
public function __construct(
    private readonly UserRepositoryInterface $repository
) {}

// 不推荐
public function __construct(
    private readonly UserRepository $repository  // 具体实现
) {}
```

### 3. 保持依赖数量合理

```php
// 推荐：依赖少于 5 个
class UserService
{
    public function __construct(
        private readonly UserRepositoryInterface $repository,
        private readonly LoggerInterface $logger
    ) {
    }
}

// 不推荐：依赖过多，需要重构
class UserService
{
    public function __construct(
        private readonly A $a,
        private readonly B $b,
        private readonly C $c,
        private readonly D $d,
        private readonly E $e,
        private readonly F $f  // 依赖过多
    ) {
    }
}
```

### 4. 使用 readonly 属性

```php
// 推荐：PHP 8.1+
public function __construct(
    private readonly UserRepositoryInterface $repository
) {}

// 传统方式
private readonly UserRepositoryInterface $repository;

public function __construct(UserRepositoryInterface $repository)
{
    $this->repository = $repository;
}
```

## 相关文档

- [容器配置](./container-config.md)：了解容器配置选项
- [组件扫描](./component-scan.md)：学习组件自动发现
- [Bean 定义](./bean-definition.md)：掌握 Bean 定义和管理
- 作用域管理：理解组件生命周期
