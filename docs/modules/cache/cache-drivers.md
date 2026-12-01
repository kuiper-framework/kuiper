# 缓存驱动

## 概述

Kuiper 缓存模块提供了多种缓存驱动，支持不同的存储介质和场景。每种驱动都有其特性和适用场景，开发者可以根据实际需求选择合适的驱动。

## 驱动接口

所有缓存驱动都实现 `DriverInterface` 接口：

```php
<?php

declare(strict_types=1);

namespace kuiper\cache\stash\driver;

interface DriverInterface
{
    /**
     * 获取缓存数据
     *
     * @param string $key 缓存键
     * @return array 包含 'data' 和 'expiration' 的数组
     */
    public function getData(string $key): array;

    /**
     * 存储缓存数据
     *
     * @param string $key 缓存键
     * @param mixed $data 缓存数据
     * @param int $expiration 过期时间戳
     * @return bool 是否成功
     */
    public function storeData(string $key, mixed $data, int $expiration): bool;

    /**
     * 清除缓存
     *
     * @param string|null $key 缓存键，null 表示清空所有
     * @return bool 是否成功
     */
    public function clear(?string $key = null): bool;

    /**
     * 清理过期缓存
     *
     * @return bool 是否成功
     */
    public function purge(): bool;
}
```

## ArrayCache

ArrayCache 是一个简单的内存缓存实现，基于 PHP 数组存储数据。

### 特性

- **存储介质**：PHP 数组
- **生命周期**：进程级，进程结束数据丢失
- **序列化**：可选
- **容量限制**：支持最大容量配置
- **适用场景**：单进程应用、测试环境

### 配置参数

```php
<?php

use kuiper\cache\ArrayCache;

$cache = new ArrayCache(
    ttl: 60,           // 默认 TTL（秒）
    capacity: 256,     // 最大缓存项数
    fillRate: 0.6,     // 清理后保留比例
    timeFactory: 'time' // 时间函数
);
```

### 使用示例

```php
<?php

declare(strict_types=1);

use kuiper\cache\ArrayCache;

$cache = new ArrayCache(
    ttl: 300,
    capacity: 1000
);

// 设置缓存
$cache->set('user:123', ['name' => 'John'], 600);

// 获取缓存
$user = $cache->get('user:123');

// 批量操作
$cache->setMultiple([
    'user:1' => ['name' => 'Alice'],
    'user:2' => ['name' => 'Bob'],
]);

// 检查缓存是否存在
if ($cache->has('user:123')) {
    echo "缓存存在\n";
}

// 删除缓存
$cache->delete('user:123');
```

### 性能特点

| 指标 | 值 | 说明 |
|------|-----|------|
| 读取速度 | 极快 | 内存直接访问 |
| 写入速度 | 极快 | 内存直接写入 |
| 持久化 | 无 | 进程结束数据丢失 |
| 并发安全 | 否 | 需要外部同步 |
| 容量限制 | 有 | 受内存限制 |

## Ephemeral

Ephemeral 是一个增强的内存缓存驱动，支持自动过期清理和序列化。

### 特性

- **存储介质**：PHP 数组
- **自动过期**：自动清理过期缓存
- **序列化支持**：可选序列化存储
- **最大生命周期**：可设置最大生命周期
- **容量管理**：自动清理超过容量的缓存

### 配置参数

```php
<?php

use kuiper\cache\stash\driver\Ephemeral;

$driver = new Ephemeral([
    'maxItems' => 1000,        // 最大缓存项数
    'serialized' => true,      // 是否序列化（兼容旧键名 serialize）
    'fillRate' => 0.6,         // 清理后保留比例
    'maxLifetime' => 7200,     // 条目最大生命周期（秒），0 表示不限制
    'allowed_classes' => true, // 反序列化白名单（true/false 或类名数组）
    'timeFactory' => 'time',   // 时间函数
]);
```

::: warning `lifetime` 不是 Ephemeral 的合法选项
`new Ephemeral(['lifetime' => 60])` 中的 `lifetime` 会被**静默忽略**。如果要限制 L1 条目的最大存活时间，请使用 `maxLifetime`。通过框架配置 `application.cache.memory.lifetime` 间接设置时，`CacheConfiguration` 会把它换算成 `maxLifetime = lifetime × 2`。
:::

### 使用示例

```php
<?php

declare(strict_types=1);

use kuiper\cache\stash\CacheItemPool;
use kuiper\cache\stash\driver\Ephemeral;

$driver = new Ephemeral([
    'maxItems' => 10000,
    'serialized' => true,
    'maxLifetime' => 3600,
]);

$pool = new CacheItemPool($driver);

// 使用缓存池
$item = $pool->getItem('config:database');
if (!$item->isHit()) {
    $config = loadDatabaseConfig();
    $item->set($config);
    $item->expiresAfter(1800);
    $pool->save($item);
}

$config = $item->get();
```

### 容量管理

Ephemeral 驱动使用以下策略管理容量：

1. **清理过期项**：首先清理所有过期的缓存项
2. **清理最旧项**：如果仍然超过容量，删除最旧的缓存项
3. **保留比例**：清理后保留指定比例的缓存项

```php
<?php

// 容量管理配置
$driver = new Ephemeral([
    'maxItems' => 1000,    // 最大 1000 项
    'fillRate' => 0.6,     // 清理后保留 60%
]);

// 当缓存项达到 1000 时：
// 1. 清理所有过期项
// 2. 如果仍超过 1000，删除最旧的项
// 3. 最终保留约 600 项（1000 * 0.6）
```

### 性能特点

| 指标 | 值 | 说明 |
|------|-----|------|
| 读取速度 | 极快 | 内存直接访问 |
| 写入速度 | 快 | 包含序列化开销 |
| 持久化 | 无 | 进程结束数据丢失 |
| 自动清理 | 是 | 自动清理过期项 |
| 容量限制 | 有 | 配置可控 |

## FileDriver

FileDriver 使用文件系统存储缓存数据，支持跨进程共享和持久化。

### 特性

- **存储介质**：文件系统
- **持久化**：支持持久化存储
- **跨进程共享**：支持多进程共享缓存
- **Swoole 集成**：协程安全的文件操作
- **版本控制**：支持缓存文件版本管理

### 配置参数

```php
<?php

use kuiper\cache\stash\driver\FileDriver;

$driver = new FileDriver([
    'dir' => '/tmp/cache',    // 缓存目录
]);
```

::: warning `ttl` 选项当前不生效
FileDriver 会读取 `ttl` 并保存到内部属性，但该属性**从未被消费**。缓存条目的过期时间由 `CacheItemPool` 的默认 TTL（默认 300 秒，可用 `application.cache.lifetime` 调整）以及 `$item->expiresAfter()` 决定。
:::

### 使用示例

```php
<?php

declare(strict_types=1);

use kuiper\cache\stash\CacheItemPool;
use kuiper\cache\stash\driver\FileDriver;

$driver = new FileDriver([
    'dir' => __DIR__.'/../cache',
]);

$pool = new CacheItemPool($driver);

// 使用缓存
$item = $pool->getItem('report:daily');
if (!$item->isHit()) {
    $report = generateDailyReport();
    $item->set($report);
    $item->expiresAfter(86400); // 24 小时
    $pool->save($item);
}

$report = $item->get();
```

### 文件结构

FileDriver 使用以下文件结构：

```
cache/
├── a1b2c3d4e5f6...cache  # 缓存文件（文件名是键的哈希值）
├── f6e5d4c3b2a1...cache
└── ...
```

每个缓存文件包含 JSON 格式数据：

```json
{
  "data": {...},
  "expiration": 1772529300,
  "version": "v1"
}
```

### 文件操作

FileDriver 使用以下策略确保文件操作的安全：

1. **原子写入**：先写入临时文件，然后重命名
2. **版本检查**：读取时检查文件版本
3. **过期清理**：自动清理过期文件
4. **协程安全**：Swoole 环境下使用协程安全操作

```php
<?php

// 文件写入过程
$tempPath = $filePath . '.tmp.' . getmypid();
writeFile($tempPath, $data);  // 写入临时文件
rename($tempPath, $filePath);  // 原子性重命名
```

### 性能特点

| 指标 | 值 | 说明 |
|------|-----|------|
| 读取速度 | 中等 | 受磁盘 I/O 影响 |
| 写入速度 | 慢 | 受磁盘 I/O 影响 |
| 持久化 | 是 | 数据持久化到磁盘 |
| 跨进程共享 | 是 | 支持多进程共享 |
| 容量限制 | 无 | 受磁盘空间限制 |

## RedisDriver

RedisDriver 使用 Redis 作为缓存存储，提供高性能的分布式缓存。

::: tip 连接方式与扩展要求
`kuiper/cache` 的 `ext-redis` 已降为 **suggest**：`RedisFactory::createConnection()`
支持纯 PHP 的 predis/predis（未装扩展时可用）；但容器里的 **`redis` Bean 只支持
ext-redis**。启用 Redis 缓存（L3）时按需二选一。
:::

### 特性

- **存储介质**：Redis
- **高性能**：基于内存的高性能缓存
- **分布式支持**：支持 Redis 集群
- **键名哈希**：最终 Redis 键为 `prefix + md5(...)`，避免键名过长
- **级联失效**：仅对以 `group.` 开头的键生效（内部机制，见下文说明）

### 配置参数

```php
<?php

use kuiper\cache\stash\driver\RedisDriver;
use Redis;

$redis = new Redis();
$redis->connect('localhost', 6379);

$driver = new RedisDriver([
    'redis' => $redis,     // Redis 实例
    'prefix' => 'myapp:',  // 键前缀
]);
```

### 使用示例

```php
<?php

declare(strict_types=1);

use kuiper\cache\stash\CacheItemPool;
use kuiper\cache\stash\driver\RedisDriver;
use Redis;

$redis = new Redis();
$redis->connect('localhost', 6379);

$driver = new RedisDriver([
    'redis' => $redis,
    'prefix' => 'myapp:',
]);

$pool = new CacheItemPool($driver);

// 使用缓存
$item = $pool->getItem('user:123');
if (!$item->isHit()) {
    $user = fetchUserFromDatabase(123);
    $item->set($user);
    $item->expiresAfter(3600);
    $pool->save($item);
}

$user = $item->get();
```

### Redis 键的映射规则

RedisDriver 的键映射规则以源码 `RedisDriver::makeKeyString()` / `normalizeKeys()` 为准：

1. 原始键按 `/` 分段，每段先做一次 md5（`normalizeKeys()`）；
2. **不以 `group.` 开头的普通键，返回 `prefix . md5(全部分段的 md5 用 '_' 拼接)` 并提前返回**，每一段都参与键名计算；
3. 只有以 `group.` 开头的键才走多级索引（`:pathdb::` 索引键 + 递增索引），支持级联失效。

因此普通键的实际映射是：

| 原始键 | 实际 Redis 键 |
|--------|---------------|
| `simple` | `prefix` + `md5(md5('simple'))` |
| `user` | `prefix` + `md5(md5('user'))` |
| `user/profile` | `prefix` + `md5(md5('user').'_'.md5('profile'))` |
| `user/profile/123` | `prefix` + `md5(md5('user').'_'.md5('profile').'_'.md5('123'))` |

单段键的键名与历史版本完全一致（分段拼接对单段键就是该段本身），升级不会使已有缓存失效；
多段路径键把所有分段都算进键名，与同首段的一级键（如 `user` 与 `user/profile`）映射到不同的 Redis 键。

::: note 多段路径键不支持级联删除
普通键（含多段路径键）的 `deleteItem()` 只删除精确键，不会级联失效 `user/` 下的子键；
需要级联失效请使用 `group.` 前缀键。另外分段以 `/` 分隔，`:` 不是分隔符（`user:123` 仍是单段键）。

批量清理时按业务约定维护键集合，或使用独立的 Redis DB / 前缀。
:::

### 性能特点

| 指标 | 值 | 说明 |
|------|-----|------|
| 读取速度 | 极快 | 内存访问 |
| 写入速度 | 极快 | 内存访问 |
| 持久化 | 可选 | Redis RDB/AOF |
| 分布式支持 | 是 | 支持 Redis 集群 |
| 容量限制 | 有 | 受 Redis 内存限制 |

::: warning `clear(null)` 按 SCAN 清理本驱动命名空间
`RedisDriver::clear(null)` 会按 `prefix + 32 位 hex` 的键形 SCAN 并删除本驱动的数据键与
`:pathdb::` 索引键，并重置本地分组索引缓存；其它前缀或非 md5 形态的键不受影响。
**共享 Redis 时请务必配置 namespace**（prefix 为空时任意 32 位 hex 键都在本驱动的
清理范围内）。`purge()` 仍是空操作；`clear($key)` 只删除精确匹配的键。
:::

## Composite

Composite 是复合驱动，可以组合多个缓存驱动，实现多级缓存。

### 特性

- **多级缓存**：支持 L1、L2、L3 多级缓存
- **自动同步**：自动同步各级缓存
- **容错机制**：部分驱动故障不影响整体
- **读取优化**：从最快的缓存开始读取

### 配置参数

```php
<?php

use kuiper\cache\stash\driver\Composite;

$composite = new Composite([
    'drivers' => [
        $ephemeralDriver,  // L1 缓存
        $fileDriver,       // L2 缓存
        $redisDriver,      // L3 缓存
    ],
]);
```

### 读取策略

```
读取顺序：L1 → L2 → L3

1. 尝试从 L1（内存）读取
   - 命中：返回数据
   - 未命中：继续 L2

2. 尝试从 L2（文件）读取
   - 命中：返回数据，同步到 L1
   - 未命中：继续 L3

3. 尝试从 L3（Redis）读取
   - 命中：返回数据，同步到 L2、L1
   - 未命中：返回 null
```

### 写入策略

```
写入顺序：L3 → L2 → L1

写入时，数据会同时写入所有驱动，
确保各级缓存数据一致。
```

### 使用示例

```php
<?php

declare(strict_types=1);

use kuiper\cache\stash\CacheItemPool;
use kuiper\cache\stash\driver\Composite;
use kuiper\cache\stash\driver\Ephemeral;
use kuiper\cache\stash\driver\FileDriver;
use kuiper\cache\stash\driver\RedisDriver;

// 创建各级驱动
$level1 = new Ephemeral(['maxItems' => 1000]);
$level2 = new FileDriver(['dir' => '/tmp/cache']);
$level3 = new RedisDriver(['redis' => $redis]);

// 组合驱动
$composite = new Composite([
    'drivers' => [$level1, $level2, $level3],
]);

$pool = new CacheItemPool($composite);

// 使用多级缓存
$item = $pool->getItem('user:123');
if (!$item->isHit()) {
    $user = fetchUserFromDatabase(123);
    $item->set($user);
    $item->expiresAfter(3600);
    $pool->save($item);  // 自动写入所有级别
}

$user = $item->get();  // 从 L1 读取
```

### 性能特点

| 指标 | 值 | 说明 |
|------|-----|------|
| L1 命中率 | 高 | 热点数据 |
| L2 命中率 | 中 | 中频数据 |
| L3 命中率 | 低 | 冷数据 |
| 总体性能 | 优秀 | 多级缓存优化 |

## 驱动选择建议

### 场景分析

| 场景 | 推荐驱动 | 原因 |
|------|----------|------|
| 单进程应用 | ArrayCache | 简单高效 |
| 多进程应用 | FileDriver | 跨进程共享 |
| 高性能需求 | RedisDriver | 内存访问 |
| 分布式系统 | RedisDriver | 分布式支持 |
| 测试环境 | ArrayCache | 无外部依赖 |
| 生产环境 | Composite | 多级缓存 |

### 性能对比

```
读取速度（从快到慢）：
Ephemeral > ArrayCache > RedisDriver > FileDriver

写入速度（从快到慢）：
Ephemeral > ArrayCache > RedisDriver > FileDriver

容量限制（从小到大）：
ArrayCache < Ephemeral < RedisDriver < FileDriver
```

### 决策树

```
需要分布式缓存？
├─ 是 → RedisDriver
└─ 否 → 需要跨进程共享？
    ├─ 是 → FileDriver
    └─ 否 → ArrayCache 或 Ephemeral
        ├─ 需要自动清理？ → Ephemeral
        └─ 简单场景 → ArrayCache
```

## 驱动配置示例

### 开发环境

```php
<?php

return [
    'application' => [
        'cache' => [
            'memory' => [
                'enabled' => true,
                'max_items' => 500,
            ],
        ],
    ],
];
```

### 测试环境

```php
<?php

return [
    'application' => [
        'cache' => [
            'memory' => [
                'enabled' => true,
                'max_items' => 1000,
            ],
            'file' => [
                'enabled' => true,
                'dir' => '/tmp/test-cache',
            ],
        ],
    ],
];
```

### 生产环境

```php
<?php

return [
    'application' => [
        'cache' => [
            'memory' => [
                'enabled' => true,
                'max_items' => 10000,
            ],
            'file' => [
                'enabled' => true,
                'dir' => '/var/cache/kuiper',
            ],
        ],
        'redis' => [
            'host' => 'redis.internal',
            'port' => 6379,
        ],
    ],
];
```

## 自定义驱动

### 实现自定义驱动

```php
<?php

declare(strict_types=1);

namespace App\Cache;

use kuiper\cache\stash\driver\AbstractDriver;

class MemcachedDriver extends AbstractDriver
{
    private \Memcached $memcached;

    protected function setOptions(array $options = []): void
    {
        $this->memcached = new \Memcached();
        $this->memcached->addServer(
            $options['host'] ?? 'localhost',
            $options['port'] ?? 11211
        );
    }

    public function getData(string $key): array
    {
        $data = $this->memcached->get($this->prefixKey($key));
        if (false === $data) {
            return [];
        }

        return $data;
    }

    public function storeData(string $key, mixed $data, int $expiration): bool
    {
        $cacheData = [
            'data' => $data,
            'expiration' => $expiration,
        ];

        return $this->memcached->set(
            $this->prefixKey($key),
            $cacheData,
            $expiration - time()
        );
    }

    public function clear(?string $key = null): bool
    {
        if (null === $key) {
            return $this->memcached->flush();
        }

        return $this->memcached->delete($this->prefixKey($key));
    }

    public function purge(): bool
    {
        // Memcached 自动清理过期项
        return true;
    }

    private function prefixKey(string $key): string
    {
        return 'cache:'.$key;
    }
}
```

### 使用自定义驱动

```php
<?php

use App\Cache\MemcachedDriver;
use kuiper\cache\stash\CacheItemPool;
use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Configuration;
use Psr\Cache\CacheItemPoolInterface;

#[Configuration]
class MemcachedCacheConfiguration
{
    #[Bean]
    public function memcachedDriver(): MemcachedDriver
    {
        return new MemcachedDriver([
            'host' => 'localhost',
            'port' => 11211,
        ]);
    }

    #[Bean('memcachedCache')]
    public function memcachedCache(MemcachedDriver $driver): CacheItemPoolInterface
    {
        $pool = new CacheItemPool($driver);
        $pool->setDefaultTtl(3600);

        return $pool;
    }
}
```

## 最佳实践

1. **根据场景选择驱动**：不同环境使用不同驱动配置
2. **合理设置容量**：避免内存溢出
3. **使用多级缓存**：提高缓存命中率
4. **监控缓存性能**：定期检查缓存命中率
5. **定期清理缓存**：避免缓存数据过多
6. **设置合理的 TTL**：平衡性能和数据新鲜度

## 下一步

- 掌握 [多级缓存](./multi-level-cache.md) 优化缓存性能
- 学习 [测试指南](./testing.md) 编写可靠的缓存代码
