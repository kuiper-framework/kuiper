# 缓存模块

## 概述

Kuiper 框架的缓存模块基于 PSR-6 和 PSR-16 标准实现，提供了强大而灵活的缓存解决方案。通过统一的缓存接口，开发者可以轻松切换不同的缓存驱动，实现高性能的应用缓存策略。

## 核心特性

### PSR 标准兼容

- **PSR-6**：实现 `CacheItemPoolInterface` 和 `CacheItemInterface`，提供完整的缓存池和缓存项功能
- **PSR-16**：实现 `CacheInterface`，提供简单缓存接口

### 多级缓存支持

- **L1 缓存**：进程内内存缓存（Ephemeral），提供最快的访问速度
- **L2 缓存**：文件缓存，支持跨进程共享
- **L3 缓存**：Redis 缓存，支持分布式共享

### 多种缓存驱动

- **ArrayCache**：内存缓存，适合单进程场景
- **Ephemeral**：临时缓存，支持自动过期清理
- **FileDriver**：文件缓存，支持持久化存储
- **RedisDriver**：Redis 缓存，支持高性能分布式缓存
- **Composite**：复合驱动，支持多级缓存

### Swoole 集成

- 支持 Swoole 协程环境
- 协程安全的文件操作
- 连接池管理

## 架构设计

```mermaid
flowchart TD
    App[应用程序]

    PSR16[PSR-16 简单缓存接口<br/>SimpleCache]
    PSR6[PSR-6 缓存池接口<br/>CacheItemPool]

    Composite[Composite<br/>复合驱动]

    Ephemeral[Ephemeral<br/>内存缓存]
    FileDriver[FileDriver<br/>文件缓存]
    RedisDriver[RedisDriver<br/>Redis 缓存]

    Memory[内存]
    FileSystem[文件系统]
    Redis[(Redis)]

    App --> PSR16
    App --> PSR6
    PSR16 --> Composite
    PSR6 --> Composite
    Composite --> Ephemeral
    Composite --> FileDriver
    Composite --> RedisDriver
    Ephemeral --> Memory
    FileDriver --> FileSystem
    RedisDriver --> Redis
```

## 快速开始

### 使用默认缓存配置

```php
<?php

declare(strict_types=1);

use kuiper\cache\CacheConfiguration;
use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;

require __DIR__.'/vendor/autoload.php';

// 构建容器（ContainerBuilder 需要 ClassLoader 与 Config 两个必填参数）
$builder = new ContainerBuilder(
    require __DIR__.'/vendor/autoload.php',
    Config::create([])
);
// CacheConfiguration 没有 #[Configuration] 属性，不会被组件扫描自动发现，
// 必须显式注册，否则缓存相关的 Bean 不存在，运行时会抛 InvalidDefinition
$builder->addConfiguration(new CacheConfiguration());
$container = $builder->build();

// 获取 PSR-6 缓存池
$cachePool = $container->get(\Psr\Cache\CacheItemPoolInterface::class);

// 获取缓存项
$item = $cachePool->getItem('user:123');

if (!$item->isHit()) {
    // 缓存未命中，从数据库获取数据
    $user = fetchUserFromDatabase(123);
    $item->set($user);
    $item->expiresAfter(3600); // 1小时后过期
    $cachePool->save($item);
}

$user = $item->get();
```

### 使用 PSR-16 简单缓存接口

```php
<?php

declare(strict_types=1);

use kuiper\cache\CacheConfiguration;
use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;
use Psr\SimpleCache\CacheInterface;

require __DIR__.'/vendor/autoload.php';

// 构建容器（ContainerBuilder 需要 ClassLoader 与 Config 两个必填参数）
$builder = new ContainerBuilder(
    require __DIR__.'/vendor/autoload.php',
    Config::create([])
);
// 必须显式注册 CacheConfiguration（该类没有 #[Configuration] 属性，不会被扫描发现）
$builder->addConfiguration(new CacheConfiguration());
$container = $builder->build();

// 获取 PSR-16 缓存实例
$cache = $container->get(CacheInterface::class);

// 设置缓存
$cache->set('user:123', ['name' => 'John', 'email' => 'john@example.com'], 3600);

// 获取缓存
$user = $cache->get('user:123', ['name' => 'Guest']);

// 删除缓存
$cache->delete('user:123');
```

### 配置 Redis 缓存

在 `src/config.php` 中添加 Redis 配置：

```php
<?php

return [
    'application' => [
        'cache' => [
            'namespace' => 'myapp',
            'lifetime' => 3600,
        ],
        'redis' => [
            'host' => 'localhost',
            'port' => 6379,
            'password' => null,
            'database' => 0,
        ],
    ],
];
```

### 启用多级缓存

```php
<?php

return [
    'application' => [
        'cache' => [
            // 全局默认 TTL（秒）。0 表示使用内置默认值 300 秒，而不是永久缓存
            'lifetime' => 3600,
            'memory' => [
                'enabled' => true,
                // 原样换算成 Ephemeral 的 max_lifetime（无倍数，60 秒就是 60 秒），
                // 这是 L1 条目存活时间的上限，不是逐条 TTL
                'lifetime' => 60,
                'max_items' => 1000,
            ],
            'file' => [
                'enabled' => true,
                'dir' => __DIR__.'/../cache',
            ],
        ],
        'redis' => [
            'host' => 'localhost',
            'port' => 6379,
        ],
    ],
];
```

::: warning 注意
- `application.cache.file.ttl`（以及 `metadata.ttl`）当前**不会被 FileDriver 消费**，缓存条目的 TTL 由 `application.cache.lifetime` / `expiresAfter()` 决定；
- `lifetime => 0` 不是永久缓存，而是使用 `CacheItemPool` 内置默认的 300 秒；
- 想要接近“永久”的缓存，需要在自定义缓存池上调用 `$pool->setDefaultTtl(3153600000)`（约 100 年）。不要传 `PHP_INT_MAX`：`CacheItem::expiresAfter()` 会用 `new DateInterval("PT{$ttl}S")` 解析，过大的值会抛 `Exception: Unknown or bad format`。
:::

## 模块文档

本模块包含以下详细文档：

- **[缓存配置](./configuration.md)**：详细说明如何配置缓存系统
- **[PSR 实现](./psr-implementation.md)**：了解 PSR-6 和 PSR-16 接口的使用
- **[缓存驱动](./cache-drivers.md)**：探索各种缓存驱动的特性和使用场景
- **[多级缓存](./multi-level-cache.md)**：掌握多级缓存策略和最佳实践
- **[测试指南](./testing.md)**：学习如何测试缓存功能

## 技术实现

Kuiper 缓存模块的核心组件：

- **CacheConfiguration**：缓存配置类，负责配置和构建缓存实例
- **CacheItemPool**：PSR-6 缓存池实现
- **SimpleCache**：PSR-16 简单缓存适配器
- **CacheItem**：缓存项，封装缓存数据
- **DriverInterface**：缓存驱动接口
- **Ephemeral**：内存缓存驱动
- **FileDriver**：文件缓存驱动
- **RedisDriver**：Redis 缓存驱动
- **Composite**：复合缓存驱动

## 设计理念

Kuiper 缓存模块遵循以下设计原则：

1. **标准兼容**：实现 PSR-6 和 PSR-16 接口，确保可互操作性（键合法性校验抛出 `kuiper\cache\stash\InvalidArgumentException`，同时实现 PSR-6 / PSR-16 的异常接口并继承原生 `\InvalidArgumentException`；其余参数校验抛原生 `\InvalidArgumentException`）
2. **高性能**：支持多级缓存，最大化缓存命中率
3. **灵活性**：支持多种缓存驱动，可根据场景选择
4. **简单易用**：提供简洁的 API，降低使用门槛
5. **可扩展性**：支持自定义缓存驱动

## 缓存策略

### 缓存层级

1. **L1 - 内存缓存**：最快但容量有限，适合热点数据
2. **L2 - 文件缓存**：跨进程共享，适合中等规模数据
3. **L3 - Redis 缓存**：分布式共享，适合大规模数据

### 缓存更新策略

- **Cache-Aside**：应用程序负责缓存读写
- **Write-Through**：写入时同步更新缓存
- **Write-Behind**：异步更新缓存

### 缓存一致性

- 使用命名空间隔离不同模块的缓存
- 支持缓存前缀避免键冲突
- Redis 驱动仅对以 `group.` 开头的键支持级联失效；普通键只删除精确键，多段路径键的所有分段都会参与键名计算，彼此不会碰撞（见[缓存驱动](./cache-drivers.md)）

## 环境变量

缓存模块支持以下环境变量：

| 变量名 | 说明 | 默认值 |
|--------|------|--------|
| `CACHE_IMPLEMENTATION` | 启用的缓存驱动（逗号分隔：memory,file,redis） | - |
| `CACHE_NAMESPACE` | 缓存命名空间（Redis 驱动中作为键前缀） | - |
| `CACHE_LIFETIME` | 默认缓存生命周期（秒），`0` 表示使用内置默认 300 秒 | 0 |
| `CACHE_MEMORY_ENABLED` | 是否启用内存缓存 | false |
| `CACHE_MEMORY_LIFETIME` | L1 条目最大存活时间上限（秒），原样作为 `max_lifetime`（无倍数换算），默认不截断 | 0 |
| `CACHE_MEMORY_MAX_ITEMS` | 内存缓存最大项数 | 1000 |
| `CACHE_MEMORY_SERIALIZE` | 是否序列化内存缓存 | false |
| `CACHE_FILE_ENABLED` | 是否启用文件缓存 | false |
| `CACHE_FILE_DIR` | 文件缓存目录 | 系统临时目录 |
| `CACHE_FILE_TTL` | 文件缓存 TTL（秒）。**当前不生效**，条目 TTL 由 `lifetime`/`expiresAfter()` 决定 | 3600 |
| `CACHE_METADATA_ENABLED` | 是否启用元数据缓存 | true |
| `CACHE_METADATA_FILE_DIR` | 元数据缓存目录 | 系统临时目录/kuiper-metadata-cache |
| `CACHE_METADATA_FILE_TTL` | 元数据缓存 TTL（秒）。**当前不生效** | 3600 |
| `CACHE_REDIS_ENABLED` | 是否启用 Redis 缓存（L3） | false |
| `REDIS_HOST` | Redis 主机 | localhost |
| `REDIS_PORT` | Redis 端口 | 6379 |
| `REDIS_PASSWORD` | Redis 密码 | - |
| `REDIS_DATABASE` | Redis 数据库 | 0 |

## 性能优化

### 选择合适的缓存驱动

- **高频访问数据**：使用内存缓存
- **跨进程共享数据**：使用 Redis 缓存
- **持久化需求**：使用文件缓存
- **Swoole 环境**：使用连接池管理 Redis 连接

## 版本要求

- PHP 8.1+
- PSR-6: `psr/cache`
- PSR-16: `psr/simple-cache`
- Redis 扩展（使用 Redis 缓存时）
- Swoole 扩展（使用 Swoole 集成时）

## 下一步

建议按以下顺序学习缓存模块：

1. 阅读 [缓存配置](./configuration.md) 了解基本配置
2. 学习 [PSR 实现](./psr-implementation.md) 掌握标准接口使用
3. 研究 [缓存驱动](./cache-drivers.md) 选择合适的缓存方案
4. 探索 [多级缓存](./multi-level-cache.md) 优化缓存性能
5. 了解 [测试指南](./testing.md) 编写可靠的缓存代码
