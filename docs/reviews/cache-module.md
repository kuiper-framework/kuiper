# Kuiper Cache 模块文档

## 目录
- [概述](#概述)
- [架构设计](#架构设计)
- [PSR 标准实现](#psr-标准实现)
- [缓存驱动](#缓存驱动)
- [配置系统](#配置系统)
- [使用示例](#使用示例)
- [高级特性](#高级特性)
- [性能优化](#性能优化)

## 概述

Kuiper Cache 模块是一个功能完整的缓存系统，遵循 PSR-6 和 PSR-16 标准，提供多种存储后端和灵活的配置选项。

### 核心特性
- ✅ **PSR-6 和 PSR-16 标准兼容**
- ✅ **多级缓存支持**（内存 + Redis）
- ✅ **Swoole 协程集成**（连接池）
- ✅ **层级键和组失效**（Hierarchical Keys）
- ✅ **自动过期和清理**
- ✅ **可扩展的驱动架构**

### 文件结构
```
src/cache/
├── CacheConfiguration.php       # 缓存配置类（DI Bean）
├── SimpleCache.php              # PSR-6 到 PSR-16 适配器
├── ArrayCache.php               # 简单内存缓存（PSR-16）
├── ChainedCache.php             # 链式缓存（PSR-16）
├── SwooleTableCache.php         # Swoole Table 缓存（PSR-16）
├── RedisFactory.php             # Redis 连接工厂
└── stash/                       # PSR-6 实现
    ├── CacheItemPool.php        # 缓存池
    ├── CacheItem.php            # 缓存项
    ├── DriverInterface.php      # 驱动接口
    └── driver/
        ├── AbstractDriver.php
        ├── RedisDriver.php      # Redis 驱动
        ├── Ephemeral.php        # 内存驱动
        └── Composite.php        # 组合驱动（多级缓存）
```

## 架构设计

### 三层架构

```
┌─────────────────────────────────────────────────┐
│         应用层 (Application Layer)              │
│  - PSR-6 CacheItemPoolInterface                 │
│  - PSR-16 CacheInterface                        │
└─────────────────┬───────────────────────────────┘
                  │
┌─────────────────┴───────────────────────────────┐
│         适配层 (Adapter Layer)                  │
│  - SimpleCache (PSR-6 → PSR-16)                │
│  - ChainedCache (多级缓存)                      │
└─────────────────┬───────────────────────────────┘
                  │
┌─────────────────┴───────────────────────────────┐
│         存储层 (Storage Layer)                  │
│  - RedisDriver (Redis)                          │
│  - Ephemeral (内存)                             │
│  - Composite (多级驱动)                         │
│  - ArrayCache (简单内存)                        │
│  - SwooleTableCache (Swoole Table)             │
└─────────────────────────────────────────────────┘
```

### 数据流

#### 读取流程（PSR-6）
```
1. 应用调用 pool->getItem($key)
2. 返回 CacheItem 对象
3. 应用调用 item->get()
4. CacheItem 从 Driver 获取数据
   └─> Composite: 先从 Ephemeral 读取，未命中再从 Redis 读取
      └─> 如果 Redis 命中，回写到 Ephemeral
5. 返回数据
```

#### 写入流程（PSR-6）
```
1. 应用调用 item->set($value)
2. 应用调用 pool->save($item)
3. CacheItem 写入 Driver
   └─> Composite: 写入所有驱动（先 Redis 后 Ephemeral）
4. 返回成功
```

## PSR 标准实现

### PSR-6: CacheItemPoolInterface

**核心实现**: `kuiper\cache\stash\CacheItemPool`

```php
use Psr\Cache\CacheItemPoolInterface;

class CacheItemPool implements CacheItemPoolInterface {
    private DriverInterface $driver;
    private int $defaultTtl = 300; // 默认 5 分钟

    // 获取缓存项
    public function getItem(string $key): CacheItemInterface;

    // 批量获取
    public function getItems(array $keys = []): iterable;

    // 检查是否存在
    public function hasItem(string $key): bool;

    // 保存缓存项
    public function save(CacheItemInterface $item): bool;

    // 删除缓存项
    public function deleteItem(string $key): bool;

    // 清空所有缓存
    public function clear(): bool;
}
```

**CacheItem 实现**: `kuiper\cache\stash\CacheItem`

```php
use Psr\Cache\CacheItemInterface;

class CacheItem implements CacheItemInterface {
    // 获取键名
    public function getKey(): string;

    // 获取值（延迟加载）
    public function get(): mixed;

    // 检查是否命中
    public function isHit(): bool;

    // 设置值
    public function set(mixed $value): static;

    // 设置过期时间（DateTime）
    public function expiresAt(?\DateTimeInterface $expiration): static;

    // 设置过期时间（相对时间秒数）
    public function expiresAfter(\DateInterval|int|null $time): static;

    // 保存到缓存
    public function save(): bool;
}
```

### PSR-16: SimpleCacheInterface

**适配器**: `kuiper\cache\SimpleCache`

将 PSR-6 CacheItemPool 转换为 PSR-16 SimpleCache：

```php
use Psr\SimpleCache\CacheInterface;
use Psr\Cache\CacheItemPoolInterface;

class SimpleCache implements CacheInterface {
    public function __construct(
        private readonly CacheItemPoolInterface $pool
    ) {}

    // 获取值，未命中返回默认值
    public function get($key, $default = null): mixed;

    // 设置值
    public function set($key, $value, $ttl = null): bool;

    // 删除值
    public function delete($key): bool;

    // 批量获取
    public function getMultiple($keys, $default = null): iterable;

    // 批量设置
    public function setMultiple($values, $ttl = null): bool;

    // 批量删除
    public function deleteMultiple($keys): bool;

    // 检查键是否存在
    public function has($key): bool;
}
```

## 缓存驱动

### DriverInterface

所有缓存驱动必须实现此接口：

```php
namespace kuiper\cache\stash;

interface DriverInterface {
    /**
     * 获取数据
     * @return array ['data' => mixed, 'expiration' => int] 或空数组
     */
    public function getData(string $key): array;

    /**
     * 存储数据
     * @param string $key 键名
     * @param mixed $data 数据
     * @param int $expiration 过期时间戳
     */
    public function storeData(string $key, mixed $data, int $expiration): bool;

    /**
     * 清除缓存
     * @param string|null $key 键名，null 表示清空全部
     */
    public function clear(?string $key = null): bool;

    /**
     * 清理过期数据
     */
    public function purge(): bool;
}
```

### RedisDriver

**功能**:
- Redis 作为持久化存储
- 支持层级键（Hierarchical Keys）
- 支持组失效（Group Invalidation）
- 内置键缓存优化

**关键特性**:

#### 1. 层级键
```php
// 一级键（简单路径）
$key = 'user:profile';
// 实际存储: md5('user:profile')

// 二级键（支持级联删除）
$key = 'group.user/profile';
// 实际存储: md5('cache:::group_user_0:::profile_1')

// 三级键
$key = 'group.user/posts/comments';
// 实际存储: md5('cache:::group_user_0:::posts_1:::comments_2')
```

#### 2. 组失效
```php
// 创建组键
$groupKey = 'group.active-users';
$redisDriver->clear($groupKey); // 增加组索引

// 在组下创建子键
$userKey = 'group.active-users/user:123';
$cacheItem = $pool->getItem($userKey);
$cacheItem->set($userData);
$pool->save($cacheItem);

// 失效整个组（所有子键都会失效）
$redisDriver->clear($groupKey);
```

**配置**:
```php
$driver = new RedisDriver([
    'redis' => $redisClient,     // \Redis 实例
    'prefix' => 'app:',          // 键前缀
]);
```

**性能优化**:
- 一级键不做索引（性能最优）
- 键路径缓存（减少 Redis GET 调用）
- 批量操作支持

### Ephemeral

**功能**:
- 内存存储（数组实现）
- 自动容量管理
- 自动过期清理
- 可配置序列化

**配置选项**:
```php
$driver = new Ephemeral([
    'maxItems' => 1000,        // 最大条目数
    'lifetime' => 60,          // 默认生存时间（秒）
    'maxLifetime' => 120,      // 最大生存时间（秒）
    'serialize' => true,       // 是否序列化
    'fillRate' => 0.6,         // 清理后的填充率
    'timeFactory' => 'time',   // 时间工厂
]);
```

**容量管理**:
```php
// 当达到 maxItems 时触发清理
public function storeData(string $key, mixed $data, int $expiration): bool {
    if ($this->maxItems > 0 && count($this->store) >= $this->maxItems) {
        $this->purge(); // 清理过期项和最老的项
    }
    // ...
}

// 清理逻辑
public function purge(): bool {
    // 1. 删除过期项
    // 2. 如果仍超过容量，保留 60% 的最新项
    if ($count > $this->maxItems) {
        $this->store = array_slice($this->store, -1 * (int) ($this->maxItems * 0.6));
    }
}
```

### Composite

**功能**:
- 多级缓存实现
- 自动回源（Cache-Aside 模式）
- 读穿透写

**工作原理**:

#### 读取（getData）
```php
public function getData(string $key): array {
    $failedDrivers = [];

    foreach ($this->drivers as $driver) {
        if ($return = $driver->getData($key)) {
            // 在后续驱动中未命中，回写数据
            foreach (array_reverse($failedDrivers) as $failedDriver) {
                $failedDriver->storeData($key, $return['data'], $return['expiration']);
            }
            return $return;
        }
        $failedDrivers[] = $driver;
    }

    return []; // 所有驱动都未命中
}
```

**流程**:
```
1. 尝试从 Ephemeral 读取
   └─> 命中: 返回数据
   └─> 未命中: 记录到 failedDrivers

2. 尝试从 Redis 读取
   └─> 命中:
       - 回写到 Ephemeral
       - 返回数据
   └─> 未命中: 返回空数组
```

#### 写入（storeData）
```php
public function storeData(string $key, mixed $data, int $expiration): bool {
    // 反向遍历（先 Redis 后 Ephemeral）
    $drivers = array_reverse($this->drivers);
    foreach ($drivers as $driver) {
        $driver->storeData($key, $data, $expiration);
    }
    return true;
}
```

**典型配置**（L1: 内存，L2: Redis）:
```php
$memoryDriver = new Ephemeral(['maxItems' => 1000, 'lifetime' => 60]);
$redisDriver = new RedisDriver(['redis' => $redis, 'prefix' => 'app:']);

$compositeDriver = new Composite([
    'drivers' => [$memoryDriver, $redisDriver]
]);

$pool = new CacheItemPool($compositeDriver);
```

### ArrayCache

**功能**:
- 简单内存缓存（PSR-16）
- 固定容量和 TTL
- 轻量级实现

**使用场景**:
- 单元测试
- 短生命周期数据
- 不需要持久化的场景

```php
use kuiper\cache\ArrayCache;

$cache = new ArrayCache(
    ttl: 60,          // 默认 TTL
    capacity: 256,    // 最大条目数
    fillRate: 0.6     // 清理后保留 60%
);

$cache->set('key', 'value');
$value = $cache->get('key');
```

### SwooleTableCache

**功能**:
- 基于 Swoole Table 的内存缓存
- 进程间共享
- 高性能读写

**配置**:
```php
use kuiper\cache\SwooleTableCache;

$cache = new SwooleTableCache(
    ttl: 60,           // 默认 TTL
    capacity: 1024,    // 表容量
    size: 512          // 每条记录的大小（字节）
);

$cache->set('key', $data);
$value = $cache->get('key');
```

**注意**:
- 需要 Swoole 扩展
- 数据存储在内存表中，进程重启丢失
- 适合 Swoole Server 场景

### ChainedCache

**功能**:
- 链式缓存（PSR-16）
- 依次查询多个缓存
- 写入时同步到所有缓存

**使用示例**:
```php
use kuiper\cache\ChainedCache;
use kuiper\cache\ArrayCache;
use kuiper\cache\SwooleTableCache;

$l1 = new ArrayCache(ttl: 60);
$l2 = new SwooleTableCache(ttl: 3600);

$chainedCache = new ChainedCache([$l1, $l2]);

// 读取：先 L1，未命中再 L2
$value = $chainedCache->get('key');

// 写入：同步到 L1 和 L2
$chainedCache->set('key', $value);
```

## 配置系统

### CacheConfiguration

**自动配置类**，通过 DI 容器自动配置缓存组件：

```php
use kuiper\di\attribute\Configuration;

#[Configuration]
class CacheConfiguration implements DefinitionConfiguration {
    // ...
}
```

### 默认配置

```php
'application' => [
    'cache' => [
        'implementation' => env('CACHE_IMPLEMENTATION'),
        'namespace' => env('CACHE_NAMESPACE'),
        'lifetime' => (int) env('CACHE_LIFETIME', '0'),
        'memory' => [
            'enabled' => 'true' === env('CACHE_MEMORY_ENABLED'),
            'lifetime' => (int) env('CACHE_MEMORY_LIFETIME', '1'),
            'max_items' => (int) env('CACHE_MEMORY_MAX_ITEMS', '1000'),
            'serialize' => 'true' === env('CACHE_MEMORY_SERIALIZE'),
        ],
    ],
    'redis' => [
        'host' => env('REDIS_HOST', 'localhost'),
        'port' => (int) env('REDIS_PORT', '6379'),
        'password' => env('REDIS_PASSWORD'),
        'database' => (int) env('REDIS_DATABASE', '0'),
    ],
]
```

### 可用的 Bean

#### 1. `memoryCache` (CacheItemPoolInterface)
```php
#[Bean('memoryCache')]
public function memoryCache(Ephemeral $driver): CacheItemPoolInterface
```

内存缓存池，使用 Ephemeral 驱动。

#### 2. `\Redis` (Redis)
```php
#[Bean]
public function redis(ContainerInterface $container, array $redisConfig): \Redis
```

创建 Redis 连接：
- 如果启用 Swoole 协程，使用连接池
- 否则使用直接连接

#### 3. `Ephemeral` (Ephemeral)
```php
#[Bean]
public function stashEphemeralDriver(array $config): Ephemeral
```

内存驱动，从 `application.cache.memory` 读取配置。

#### 4. `kuiperCacheItemPool` (CacheItemPoolInterface)
```php
#[Bean]
public function kuiperCacheItemPool(ContainerInterface $container): CacheItemPoolInterface
```

主缓存池：
- 如果 `application.cache.memory.enabled` = true，使用 Composite 驱动（Ephemeral + Redis）
- 否则只使用 Redis 驱动

#### 5. `simpleCache` (CacheInterface)
```php
#[Bean]
public function simpleCache(CacheItemPoolInterface $cacheItemPool): CacheInterface
```

PSR-16 SimpleCache，封装 CacheItemPool。

### 环境变量

| 变量名 | 说明 | 默认值 |
|--------|------|--------|
| `CACHE_IMPLEMENTATION` | 缓存实现类 | - |
| `CACHE_NAMESPACE` | Redis 键前缀 | - |
| `CACHE_LIFETIME` | 默认 TTL（秒） | `0` |
| `CACHE_MEMORY_ENABLED` | 启用内存缓存 | `false` |
| `CACHE_MEMORY_LIFETIME` | 内存缓存 TTL（秒） | `1` |
| `CACHE_MEMORY_MAX_ITEMS` | 内存缓存最大条目 | `1000` |
| `CACHE_MEMORY_SERIALIZE` | 内存缓存序列化 | `false` |
| `REDIS_HOST` | Redis 主机 | `localhost` |
| `REDIS_PORT` | Redis 端口 | `6379` |
| `REDIS_PASSWORD` | Redis 密码 | - |
| `REDIS_DATABASE` | Redis 数据库 | `0` |

### 使用配置

#### 在 `src/container.php` 中启用：

```php
return [
    'configuration' => [
        \kuiper\cache\CacheConfiguration::class,
    ],
];
```

#### 在 `src/config.php` 中自定义：

```php
return [
    'application' => [
        'cache' => [
            'namespace' => 'myapp:',
            'lifetime' => 3600,
            'memory' => [
                'enabled' => true,
                'lifetime' => 60,
                'max_items' => 10000,
            ],
        ],
        'redis' => [
            'host' => '127.0.0.1',
            'port' => 6379,
            'password' => 'secret',
            'database' => 1,
        ],
    ],
];
```

## 使用示例

### 基本使用（PSR-6）

```php
use Psr\Cache\CacheItemPoolInterface;

class UserService {
    public function __construct(
        private readonly CacheItemPoolInterface $cachePool
    ) {}

    public function getUser(int $id): array {
        $key = 'user:'.$id;
        $item = $this->cachePool->getItem($key);

        if ($item->isHit()) {
            return $item->get();
        }

        // 从数据库加载
        $user = $this->loadFromDatabase($id);

        // 缓存 1 小时
        $item->set($user);
        $item->expiresAfter(3600);
        $this->cachePool->save($item);

        return $user;
    }
}
```

### 简化使用（PSR-16）

```php
use Psr\SimpleCache\CacheInterface;

class UserService {
    public function __construct(
        private readonly CacheInterface $cache
    ) {}

    public function getUser(int $id): ?array {
        $key = 'user:'.$id;

        // 尝试从缓存获取
        $user = $this->cache->get($key);
        if ($user !== null) {
            return $user;
        }

        // 从数据库加载
        $user = $this->loadFromDatabase($id);

        // 缓存 1 小时
        $this->cache->set($key, $user, 3600);

        return $user;
    }
}
```

### 批量操作

```php
use Psr\SimpleCache\CacheInterface;

class ProductService {
    public function __construct(
        private readonly CacheInterface $cache
    ) {}

    public function getProducts(array $ids): array {
        $keys = array_map(fn($id) => 'product:'.$id, $ids);

        // 批量获取
        $values = $this->cache->getMultiple($keys, null);

        $products = [];
        $missingIds = [];

        foreach ($values as $key => $value) {
            if ($value !== null) {
                $id = substr($key, strlen('product:'));
                $products[$id] = $value;
            } else {
                $id = substr($key, strlen('product:'));
                $missingIds[] = $id;
            }
        }

        // 加载缺失的数据
        if (!empty($missingIds)) {
            $loadedProducts = $this->loadFromDatabase($missingIds);

            // 批量缓存
            $toCache = [];
            foreach ($loadedProducts as $product) {
                $products[$product['id']] = $product;
                $toCache['product:'.$product['id']] = $product;
            }
            $this->cache->setMultiple($toCache, 3600);
        }

        return $products;
    }
}
```

### 组失效

```php
use Psr\Cache\CacheItemPoolInterface;

class PostService {
    public function __construct(
        private readonly CacheItemPoolInterface $cachePool,
        private readonly DriverInterface $driver
    ) {}

    public function getUserPosts(int $userId): array {
        $key = 'group.user-posts/user:'.$userId;
        $item = $this->cachePool->getItem($key);

        if ($item->isHit()) {
            return $item->get();
        }

        $posts = $this->loadPostsFromDatabase($userId);

        $item->set($posts);
        $item->expiresAfter(3600);
        $this->cachePool->save($item);

        return $posts;
    }

    public function clearUserPostsCache(int $userId): void {
        // 清除组键（所有子键都会失效）
        $this->driver->clear('group.user-posts');
    }
}
```

### 直接使用 ArrayCache

```php
use kuiper\cache\ArrayCache;

class TestService {
    private ArrayCache $cache;

    public function __construct() {
        $this->cache = new ArrayCache(
            ttl: 60,
            capacity: 1000
        );
    }

    public function getData(string $key): mixed {
        return $this->cache->get($key);
    }

    public function setData(string $key, mixed $value): void {
        $this->cache->set($key, $value);
    }
}
```

### 自定义缓存池

```php
use kuiper\cache\stash\CacheItemPool;
use kuiper\cache\stash\driver\RedisDriver;
use kuiper\cache\stash\driver\Ephemeral;
use kuiper\cache\stash\driver\Composite;

class CachePoolFactory {
    public static function create(): CacheItemPoolInterface {
        // L1: 内存缓存
        $memoryDriver = new Ephemeral([
            'maxItems' => 10000,
            'lifetime' => 60,
            'serialize' => true,
        ]);

        // L2: Redis 缓存
        $redis = new \Redis();
        $redis->connect('127.0.0.1', 6379);
        $redisDriver = new RedisDriver([
            'redis' => $redis,
            'prefix' => 'custom:',
        ]);

        // 组合驱动
        $compositeDriver = new Composite([
            'drivers' => [$memoryDriver, $redisDriver]
        ]);

        // 创建缓存池
        $pool = new CacheItemPool($compositeDriver);
        $pool->setDefaultTtl(3600);

        return $pool;
    }
}
```

## 高级特性

### Swoole 协程集成

当启用 Swoole 协程时，Redis 连接自动使用连接池：

```php
#[Bean]
public function redis(ContainerInterface $container, array $redisConfig): \Redis
{
    $connect = static function () use ($redisConfig) {
        return RedisFactory::createConnection(
            RedisFactory::buildDsn($redisConfig),
            $redisConfig
        );
    };

    if (Coroutine::isEnabled()) {
        // 使用连接池代理
        return ConnectionProxyGenerator::create(
            $container->get(PoolFactoryInterface::class),
            \Redis::class,
            $connect
        );
    } else {
        // 直接连接
        return $connect();
    }
}
```

**优势**:
- 自动连接池管理
- 协程友好的并发访问
- 连接复用，减少开销

### 时间工厂

支持自定义时间函数（便于测试）：

```php
use kuiper\cache\ArrayCache;

// 默认使用 time()
$cache = new ArrayCache(60, 256, 0.6, 'time');

// 自定义时间工厂
$cache = new ArrayCache(
    ttl: 60,
    capacity: 256,
    fillRate: 0.6,
    timeFactory: function() {
        return microtime(true); // 使用微秒时间
    }
);

// 测试用例
class CacheTest extends TestCase {
    public function testExpiration() {
        $currentTime = 0;
        $cache = new ArrayCache(
            ttl: 60,
            capacity: 256,
            timeFactory: function() use (&$currentTime) {
                return $currentTime;
            }
        );

        $cache->set('key', 'value');
        $this->assertTrue($cache->has('key'));

        $currentTime = 61; // 模拟时间流逝
        $this->assertFalse($cache->has('key'));
    }
}
```

### 序列化控制

**Ephemeral 驱动**:
```php
$driver = new Ephemeral([
    'serialize' => true,  // 启用序列化（默认）
]);

$driver = new Ephemeral([
    'serialize' => false, // 禁用序列化（更快，但只能存储简单类型）
]);
```

**ArrayCache**:
- 自动序列化（使用 `serialize`/`unserialize`）
- 支持对象存储

**SwooleTableCache**:
- 自动序列化
- 通过 `serialize()` 和 `unserialize()` 方法可覆盖

### Redis 连接工厂

`RedisFactory` 支持多种 DSN 格式：

```php
use kuiper\cache\RedisFactory;

// 简单 TCP 连接
$redis = RedisFactory::createConnection('redis://localhost');

// 带密码
$redis = RedisFactory::createConnection('redis:password@localhost');

// 指定端口
$redis = RedisFactory::createConnection('redis://localhost:6379');

// 指定数据库
$redis = RedisFactory::createConnection('redis://localhost/1');

// Unix Socket
$redis = RedisFactory::createConnection('redis:///var/run/redis.sock');

// Redis Cluster
$redis = RedisFactory::createConnection('redis://localhost?redis_cluster=1');

// TLS
$redis = RedisFactory::createConnection('rediss://localhost');
```

## 性能优化

### 多级缓存配置

**推荐配置**（L1: 内存，L2: Redis）:

```php
'application' => [
    'cache' => [
        'memory' => [
            'enabled' => true,
            'lifetime' => 60,        // L1: 1 分钟
            'max_items' => 10000,    // 容量
        ],
        'lifetime' => 3600,          // L2: 1 小时
    ],
]
```

**性能分析**:
```
读取命中率分布:
- L1 命中: ~80% (内存访问，~0.1ms)
- L1 未命中，L2 命中: ~18% (Redis 访问，~1ms，回写 L1)
- 全部未命中: ~2% (数据库访问，~50ms)

平均响应时间 = 0.8×0.1 + 0.18×1 + 0.02×50 ≈ 1.08 ms
（无缓存: 50 ms）

提升: ~46 倍
```

### 键设计最佳实践

#### ✅ 推荐的键设计

```php
// 1. 使用命名空间
'user:'.$id;
'product:'.$id;
'session:'.$token;

// 2. 层级结构（支持组失效）
'group.user-list/all';
'group.user-list/active';

// 3. 描述性键名
'user:profile:'.$id;
'user:posts:'.$id;
'user:settings:'.$id;
```

#### ❌ 避免的键设计

```php
// 1. 避免过长的键
'this_is_a_very_long_cache_key_name_that_may_impact_performance'

// 2. 避免特殊字符（除了 : / - _）
'user@profile#123'

// 3. 避免无意义的键
'key1', 'key2', 'key3'
```

### TTL 策略

```php
// 热点数据：短 TTL
$cache->set('hot:key', $data, 60); // 1 分钟

// 温数据：中等 TTL
$cache->set('warm:key', $data, 3600); // 1 小时

// 冷数据：长 TTL
$cache->set('cold:key', $data, 86400); // 1 天

// 永久数据：null 或 0
$cache->set('permanent:key', $data, null);
```

### 容量规划

**Ephemeral 驱动**:

```php
// 计算公式:
// maxItems = (平均数据大小 × 预期条目数) / 内存限制

// 示例:
// 平均数据大小: 1 KB
// 预期条目数: 10,000
// 内存限制: 10 MB
maxItems = (1024 × 10000) / (10 × 1024 × 1024) ≈ 1000

$driver = new Ephemeral([
    'maxItems' => 1000,
    'lifetime' => 60,
    'fillRate' => 0.6, // 清理后保留 60%
]);
```

**SwooleTableCache**:

```php
// 计算公式:
// capacity = 预期条目数
// size = (平均数据大小 × 1.5) // 预留序列化开销

// 示例:
// 平均数据大小: 512 Bytes
// 预期条目数: 10,000

$cache = new SwooleTableCache(
    ttl: 60,
    capacity: 10000,
    size: 512 * 1.5 ≈ 768
);
```

### 监控指标

建议监控以下指标：

```php
class CacheMonitor {
    public function __construct(
        private readonly CacheItemPoolInterface $pool
    ) {}

    public function getStats(): array {
        // 获取命中率
        $hits = 0;
        $misses = 0;

        // 监控条目数
        $itemCount = 0;

        // 监控内存使用
        $memoryUsage = memory_get_usage();

        return [
            'hits' => $hits,
            'misses' => $misses,
            'hit_rate' => $hits / ($hits + $misses),
            'item_count' => $itemCount,
            'memory_usage' => $memoryUsage,
        ];
    }
}
```

## 故障排查

### 常见问题

#### 1. 缓存未命中

**症状**: `isHit()` 返回 false

**排查**:
```php
$item = $pool->getItem('key');
var_dump($item->isHit()); // false

// 检查驱动
var_dump($driver->getData('key')); // []

// 检查过期时间
$data = $driver->getData('key');
var_dump($data['expiration']); // 可能已过期
var_dump(time()); // 当前时间
```

**解决**:
- 增加 TTL
- 检查系统时间是否正确
- 验证键名是否正确

#### 2. Redis 连接失败

**症状**: `RedisException`

**排查**:
```php
try {
    $redis = new \Redis();
    $redis->connect('127.0.0.1', 6379);
    var_dump($redis->ping()); // 应该返回 +PONG
} catch (\RedisException $e) {
    var_dump($e->getMessage());
}
```

**解决**:
- 检查 Redis 服务是否运行
- 验证主机和端口配置
- 检查防火墙规则

#### 3. 内存缓存溢出

**症状**: 频繁清理，命中率下降

**排查**:
```php
// 监控容量
$driver = new Ephemeral(['maxItems' => 1000]);
// 添加超过 1000 个条目
// 观察是否频繁触发 purge()
```

**解决**:
- 增加 `maxItems`
- 减少 TTL
- 使用 Redis 作为二级缓存

### 性能测试

```php
use PHPUnit\Framework\TestCase;

class CachePerformanceTest extends TestCase {
    public function testReadPerformance() {
        $pool = $this->createCachePool();

        // 预热
        for ($i = 0; $i < 1000; $i++) {
            $item = $pool->getItem('key:'.$i);
            $item->set('value'.$i);
            $item->expiresAfter(3600);
            $pool->save($item);
        }

        // 测试读取
        $start = microtime(true);
        for ($i = 0; $i < 10000; $i++) {
            $key = 'key:'.($i % 1000);
            $item = $pool->getItem($key);
            $value = $item->get();
        }
        $duration = microtime(true) - $start;

        echo "读取 10000 次耗时: {$duration} 秒\n";
        echo "平均: ".($duration * 1000 / 10000)." 毫秒\n";

        // 目标: < 0.5 毫秒/次
        $this->assertLessThan(0.0005, $duration / 10000);
    }
}
```

## 最佳实践总结

1. **使用 PSR-16 获得更简单的 API**
   ```php
   // 推荐
   $cache->get('key', $default);
   $cache->set('key', $value, $ttl);

   // 也可以，但更复杂
   $item = $pool->getItem('key');
   $item->set($value);
   $pool->save($item);
   ```

2. **启用多级缓存**
   - L1（内存）: 短 TTL，高命中率
   - L2（Redis）: 长 TTL，持久化

3. **使用命名空间避免键冲突**
   ```php
   'module:feature:id'
   ```

4. **批量操作提高性能**
   ```php
   $cache->getMultiple($keys);
   $cache->setMultiple($values);
   ```

5. **监控命中率**
   ```php
   $hitRate = $hits / ($hits + $misses);
   // 目标: > 80%
   ```

6. **合理设置 TTL**
   - 避免过短（缓存穿透）
   - 避免过长（数据过期）

7. **使用组失效管理相关缓存**
   ```php
   'group.user-posts/user:'.$id
   ```

8. **在 Swoole 环境中使用连接池**
   ```php
   // 自动启用
   Coroutine::isEnabled()
   ```

9. **为测试注入时间工厂**
   ```php
   $cache = new ArrayCache(60, 256, 0.6, function() use (&$time) {
       return $time;
   });
   ```

10. **定期清理过期数据**
    ```php
    $driver->purge(); // Ephemeral
    // Redis 自动过期
    ```
