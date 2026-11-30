# Bean 定义

## 概述

Bean 是 Kuiper DI 模块中由容器管理的对象实例。通过 `#[Bean]` 属性，开发者可以在配置类中定义和配置复杂的 Bean，实现类似 Spring Framework 的 Bean 管理功能。

## #[Bean] 属性

`#[Bean]` 属性用于标记配置类中的方法，使其返回值成为容器管理的 Bean。

### 基本用法

```php

#[Configuration]
class AppConfiguration
{
    #[Bean]
    public function databaseConnection(): Connection
    {
        return new Connection('localhost', 3306, 'user', 'pass');
    }
}
```

### 命名 Bean

```php
#[Bean('redisCache')]
public function cache(): CacheInterface
{
    return new RedisCache('redis://localhost');
}
```

**使用场景**：
- Bean 名称与类型不同时
- 需要按名称获取 Bean 时
- 同一类型有多个实现时

## #[Configuration] 类

配置类是包含 Bean 定义方法的特殊组件类。

### 基本配置类

```php

#[Configuration]
class DatabaseConfiguration
{
    #[Bean]
    public function connection(): Connection
    {
        return new Connection('localhost', 3306);
    }
}
```

### 配置类特点

1. **自动扫描**：带 `#[Configuration]` 的类会被自动扫描
2. **单例管理**：配置类本身是单例
3. **依赖注入**：配置类可以注入其他依赖

### 配置类依赖

```php
use kuiper\di\DefinitionConfiguration;

#[Configuration(dependsOn: [DatabaseConfiguration::class])]
class CacheConfiguration implements DefinitionConfiguration
{
    #[Bean]
    public function cache(Connection $connection): CacheInterface
    {
        return new RedisCache($connection);
    }

    public function getDefinitions(): array
    {
        // 可以返回额外的定义
        return [];
    }
}
```

**注意**：`dependsOn` 确保配置类的加载顺序，防止依赖未就绪的问题。

## Bean 命名规则

### 自动命名（默认）

当不指定 Bean 名称时，使用以下规则（源码：`ConfigurationDefinitionLoader::resolveBeanName()`）：

1. **方法返回类型**：只要返回类型**不是内置类型**（int/string/bool 等），就使用该类型的**完全限定名**（FQN）作为 Bean 名称——即使返回的是接口
2. **方法名**：仅当返回类型是内置类型、`void` 或没有声明返回类型时，才退化为方法名

```php
use Psr\SimpleCache\CacheInterface;

#[Bean]
public function databaseConnection(): Connection  // Bean 名称：App\...\Connection 的 FQN
{
    return new Connection('localhost', 3306);
}

#[Bean]
public function cache(): CacheInterface  // Bean 名称：Psr\SimpleCache\CacheInterface（不是 "cache"）
{
    return new RedisCache();
}

#[Bean('cache')]                         // 显式命名才得到 "cache"
public function cacheBean(): CacheInterface
{
    return new RedisCache();
}
```

### 显式命名

```php
#[Bean('primaryCache')]
public function cache(): CacheInterface
{
    return new RedisCache();
}
```

### 按类型获取

```php
// 通过类型获取（推荐）
$cache = $container->get(CacheInterface::class);

// 通过名称获取
$cache = $container->get('primaryCache');
```

## Bean 依赖注入

### 构造器注入

```php
#[Configuration]
class ServiceConfiguration
{
    #[Bean]
    public function userService(Connection $connection): UserService
    {
        // $connection 会自动注入
        return new UserService($connection);
    }
}
```

### 参数注入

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

### Bean 间依赖

```php
#[Configuration]
class AppConfiguration
{
    #[Bean]
    public function connection(): Connection
    {
        return new Connection('localhost', 3306);
    }

    #[Bean]
    public function userRepository(Connection $connection): UserRepository
    {
        // 自动注入 connection Bean
        return new UserRepository($connection);
    }

    #[Bean]
    public function userService(UserRepository $repository): UserService
    {
        // 自动注入 userRepository Bean
        return new UserService($repository);
    }
}
```

## Bean 作用域

### Singleton（默认，也是唯一的作用域）

Bean 默认是单例，容器中只存在一个实例。

```php
#[Bean]
public function connection(): Connection
{
    // 每次获取都是同一个实例
    return new Connection('localhost', 3306);
}
```

> **注意**：Kuiper 当前**没有**原型（prototype）/ 工厂作用域机制——
> 所有 Bean 定义都是容器级单例。若每次获取都需要新实例，
> 请在 Bean 方法内部自行 `new`，或把工厂方法本身注册为 Bean 并在调用处实例化。

## 条件化 Bean

### 基于配置的条件 Bean

```php
#[Configuration]
class CacheConfiguration
{
    #[Bean]
    public function cache(): CacheInterface
    {
        if ($this->useRedis) {
            return new RedisCache('redis://localhost');
        }
        return new ArrayCache();
    }
}
```

### 多实现 Bean

```php
#[Configuration]
class CacheConfiguration
{
    #[Bean('redisCache')]
    public function redisCache(): CacheInterface
    {
        return new RedisCache('redis://localhost');
    }

    #[Bean('memcachedCache')]
    public function memcachedCache(): CacheInterface
    {
        return new MemcachedCache('memcached://localhost');
    }

    #[Bean]
    public function cache(): CacheInterface
    {
        // 默认使用 Redis
        return $this->redisCache();
    }
}
```

## Bean 初始化

### 初始化方法

```php
#[Configuration]
class DatabaseConfiguration
{
    #[Bean]
    public function connection(): Connection
    {
        $connection = new Connection('localhost', 3306);
        $connection->connect();  // 初始化连接
        return $connection;
    }
}
```

### 使用生命周期回调

```php
use DI\Attribute\Inject;

#[Configuration]
class ServiceConfiguration
{
    private LoggerInterface $logger;

    #[Inject]
    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    #[Bean]
    public function service(): Service
    {
        $service = new Service();
        $this->logger->info('Service created');
        return $service;
    }
}
```

## Bean 与组件的区别

| 特性 | Bean | Component |
|------|------|-----------|
| 定义位置 | 配置类的方法上 | 类定义上 |
| 灵活性 | 高（包含创建逻辑） | 低（自动实例化） |
| 配置复杂度 | 适合复杂配置 | 适合简单配置 |
| 依赖注入 | 完全控制 | 自动装配 |

### 使用场景

**使用 Bean**：
- 需要复杂的初始化逻辑
- 需要条件化创建
- 需要访问配置信息
- 需要创建多个相似实例

**使用 Component**：
- 简单的服务类
- 无需特殊配置
- 依赖通过构造器注入

## 高级 Bean 定义

### 嵌套配置类

```php
#[Configuration(dependsOn: [DatabaseConfiguration::class])]
class CacheConfiguration
{
    #[Bean]
    public function cache(Connection $connection): CacheInterface
    {
        // 可以依赖其他配置类的 Bean
        return new RedisCache($connection);
    }
}
```

### Bean 别名

```php
#[Configuration]
class CacheConfiguration
{
    // 一个 Bean 方法只能有一个名称：#[Bean] 未声明 IS_REPEATABLE，
    // 重复标注会抛 Error: Attribute "kuiper\di\attribute\Bean" must not be repeated
    #[Bean('cache')]
    public function redisCache(): CacheInterface
    {
        return new RedisCache();
    }
}
```

> **注意**：需要多个名称指向同一个实现时，请声明多个 Bean 方法，
> 或在方法内部返回同一个实例。

### 工厂 Bean

```php
#[Configuration]
class ClientConfiguration
{
    #[Bean]
    public function httpClientFactory(): HttpClientFactory
    {
        return new HttpClientFactory();
    }

    #[Bean]
    public function apiClient(HttpClientFactory $factory): ApiClient
    {
        return $factory->createClient([
            'base_uri' => 'https://api.example.com',
        ]);
    }
}
```

## Bean 销毁

### 析构方法

```php
#[Configuration]
class DatabaseConfiguration
{
    #[Bean]
    public function connection(): Connection
    {
        $connection = new Connection('localhost', 3306);
        register_shutdown_function(function () use ($connection) {
            $connection->close();  // 清理资源
        });
        return $connection;
    }
}
```

## 最佳实践

### 1. 按功能组织配置类

```php
#[Configuration]
class DatabaseConfiguration
{
    #[Bean('db.connection')]
    public function connection(): Connection { /* ... */ }

    #[Bean('db.repository')]
    public function repository(Connection $connection): Repository { /* ... */ }
}

#[Configuration]
class CacheConfiguration
{
    #[Bean('cache.redis')]
    public function redisCache(): CacheInterface { /* ... */ }

    #[Bean('cache.memcached')]
    public function memcachedCache(): CacheInterface { /* ... */ }
}
```

### 2. 使用接口类型

```php
#[Bean]
public function cache(): CacheInterface  // 接口类型
{
    return new RedisCache();
}
```

### 3. 命名约定

```php
// 推荐：有意义的名称
#[Bean('redisCache')]
public function redisCache(): CacheInterface { }

// 不推荐：无意义的名称
#[Bean('bean1')]
public function cache(): CacheInterface { }
```

### 4. 避免过度使用

```php
use kuiper\di\attribute\Service;
// 简单情况使用 Service（等价于 Component）
#[Service]
class SimpleService
{
    // 自动管理即可
}

// 复杂情况使用 Bean
#[Configuration]
class ComplexConfiguration
{
    #[Bean]
    public function complexService(): ComplexService
    {
        $service = new ComplexService();
        // 复杂配置...
        return $service;
    }
}
```

## 相关文档

- [容器配置](./container-config.md)：了解如何配置容器和配置类
- [组件扫描](./component-scan.md)：学习组件扫描机制
- [依赖注入模式](./injection-modes.md)：探索依赖注入的多种方式
- 作用域管理：理解 Bean 的生命周期管理
