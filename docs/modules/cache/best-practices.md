# 缓存配置指南（业务方视角）

业务方使用缓存只需要两件事：

1. **注入接口**：在构造器里注入 `Psr\SimpleCache\CacheInterface`（PSR-16，
   推荐）或 `Psr\Cache\CacheItemPoolInterface`（PSR-6），框架自动装配，
   不需要关心池与驱动的组装；
2. **配置形态**：通过应用配置的 `application.cache.*` 键或 `CACHE_*` /
   `REDIS_*` 环境变量说明「你要什么形态的缓存」。

机制原理与维护者视角的组件细节见[跨进程一致性](./consistency)与
[多级缓存](./multi-level-cache)；本文只讲怎么配、怎么用。

## 快速开始

```php
use Psr\SimpleCache\CacheInterface;

final class UserService
{
    public function __construct(
        private readonly CacheInterface $cache,   // 框架自动装配，无需任何手工组装
    ) {
    }

    public function getUser(int $id): ?array
    {
        return $this->cache->get("user/$id");
    }
}
```

不做任何配置时，默认只挂载进程内 `Ephemeral` 驱动（单进程内存缓存）。
要启用共享层（文件 / Redis）或多级链，见下面的配置清单。

## 配置清单（权威版，逐键对应 `cache/src/CacheConfiguration.php`）

### 环境变量全集

| 环境变量 | 默认值 | 作用 |
|---|---|---|
| `CACHE_IMPLEMENTATION` | （未设） | **简写**：逗号分隔的驱动列表（`memory,file,redis`），等价于开启对应驱动的 enabled/挂载；未列出的驱动不受影响。简写里的 `redis` 只负责**确保挂载**：已显式配置过 `application.cache.redis`（`allowed_classes` 白名单等子键）时原样保留，未配置时才挂载——简写和白名单可以同时用；用户显式写了 `enabled=false` 时简写不推翻（明确的关闭意图优先） |
| `CACHE_NAMESPACE` | （空） | Redis 键前缀（`RedisDriver` 的 `prefix`）。**共享 Redis 实例时必须配置**，否则整池清理会误删其它业务的键 |
| `CACHE_LIFETIME` | `0` | 缓存条目的默认 TTL（秒）；`0` 或未设 → 回落池默认 **300 秒**（`CacheItemPool::DEFAULT_TTL`），非永久 |
| `CACHE_MEMORY_ENABLED` | `false` | 启用进程内内存层（L1，`Ephemeral`） |
| `CACHE_MEMORY_LIFETIME` | `0` | L1 条目的最大生存期（秒），`0` 表示不截断；截断只影响本地层，共享层过期仍由条目 expiration 决定 |
| `CACHE_MEMORY_MAX_ITEMS` | `1000` | L1 容量上限 |
| `CACHE_MEMORY_SERIALIZE` | `false` | L1 存取是否序列化（需要缓存对象等复杂值时开启） |
| `CACHE_FILE_ENABLED` | `false` | 启用文件层（L2，`FileDriver`） |
| `CACHE_FILE_DIR` | `{tmp}/kuiper-cache-{uid}` | 文件缓存目录（按 uid 隔离 + `0700` 权限，避免共享 /tmp 泄露；缓存文件 `0600`）。`FileDriver` 构造时校验目录属主并拒绝软链目录——他人预创建的同名目录会直接抛异常 |
| `CACHE_METADATA_ENABLED` | `true` | 框架内部组件元数据缓存（`metadataCache` Bean）用文件存储 |
| `CACHE_METADATA_FILE_DIR` | `{tmp}/kuiper-metadata-cache-{uid}` | 元数据缓存目录 |
| `CACHE_REDIS_ENABLED` | `false` | 挂载 Redis 层（L3）；连接参数来自 `REDIS_*`。**显式设置时优先于 `application.cache.redis` 节点的显式配置**（`false` 能关掉已显式配置的节点）；未设置时保持旧语义：显式配置了节点即挂载 |
| `REDIS_HOST` | `localhost` | Redis 主机 |
| `REDIS_PORT` | `6379` | Redis 端口 |
| `REDIS_PASSWORD`（别名 `REDIS_PASS`） | （空） | Redis 认证密码 |
| `REDIS_DATABASE` | `0` | Redis database 编号 |

### application.cache.* 配置键

与上表环境变量一一对应（`config.php` 写法，优先于环境变量缺省值的合并
规则见 `mergeWhenAbsent`——配置里显式写了的键不被环境变量覆盖）：

```php
return [
    'application' => [
        'cache' => [
            // 简写：逗号分隔的驱动列表；'redis' 只负责确保挂载，
            // 已显式配置的 redis 节点（allowed_classes 等）原样保留
            'implementation' => 'memory,file',
            'namespace' => 'my-app:',
            'lifetime' => 3600,
            'memory' => [
                'enabled' => true,
                'lifetime' => 0,
                'max_items' => 1000,
                'serialize' => false,
            ],
            'file' => [
                'enabled' => false,
                'dir' => '/var/cache/my-app',
            ],
            'metadata' => [
                'enabled' => true,
                'dir' => '/var/cache/my-app-metadata',
            ],
            'redis' => [                          // enabled=false 显式关闭；null 为不挂载
                'enabled' => true,                // 挂载开关：显式写的值 > CACHE_REDIS_ENABLED > 节点存在性
                'allowed_classes' => false,       // 反序列化白名单，默认 false；支持 'App\Dto\*' 通配（见下文安全）
            ],
        ],
        'redis' => [                              // Redis 连接参数（cache 与其它 Redis 用途共用）
            'host' => '127.0.0.1',
            'port' => 6379,
            'password' => 'secret',
            'database' => 0,
        ],
    ],
];
```

两个专用键不在环境变量清单里：

- `application.cache.redis.allowed_classes`（默认 `false`）：Redis 反序列化
  白名单，支持精确类名与命名空间通配（`'App\Dto\*'`）混用，见下文安全一节；
- `application.redis.class` / `application.redis.tracer`：由 otel 包的
  配置写入（启用 Redis 埋点时自动装配 `TracingRedis`），业务方不手动配置。

## 典型形态怎么配

**纯进程内缓存（单进程脚本 / CLI）**——什么都不配即可（兜底 `Ephemeral`），
或显式 `CACHE_MEMORY_ENABLED=true` 调容量。

**本地文件缓存（单机、无 Redis）**：

```bash
CACHE_FILE_ENABLED=true
CACHE_FILE_DIR=/var/cache/my-app
CACHE_LIFETIME=3600
```

**分布式 Redis 缓存（最常见）**：

```bash
CACHE_REDIS_ENABLED=true
CACHE_NAMESPACE=my-app:
CACHE_LIFETIME=3600
REDIS_HOST=10.0.0.5
REDIS_PASSWORD=secret
```

**本地 L1 + Redis 的多级链（多实例微服务推荐）**：

```bash
CACHE_IMPLEMENTATION=memory,redis
CACHE_NAMESPACE=my-app:
REDIS_HOST=10.0.0.5
```

`memory,redis` 简写后驱动按 **L1 内存 → L3 Redis** 顺序组链（配置代码
固定的组装顺序：memory → file → redis）。多级链的层间语义（写穿、miss
回填、失效传播）见[多级缓存](./multi-level-cache)。

**跨进程失效广播**：多实例且启用了内存层时，删除后其它进程的本地层存在
最长 `CACHE_MEMORY_LIFETIME`（或其默认行为）的脏读窗口。广播机制的启用
与订阅器接线见[跨进程一致性](./consistency#失效广播跨进程失效一致性)——
业务方需要做的只有两件事：常驻进程里运行订阅器（swoole 场景放独立
worker），删除后调用广播器；两者都直接用容器里的 `\Redis` Bean。

## TTL 怎么配

- 全局默认：`CACHE_LIFETIME=3600`（写入 `CacheItemPool::setDefaultTtl`，
  PSR-16 `set()` 不传 TTL 时生效）。**未配 `CACHE_LIFETIME`（或配 0）时，
  条目按池默认 `CacheItemPool::DEFAULT_TTL = 300` 秒过期，而非永久**——
  `getItem()` 会统一注入该默认过期；
- L1 截断：`CACHE_MEMORY_LIFETIME`（本地层条目最大生存期，0 不截断）；
- 条目级覆盖：`$cache->set($key, $value, 60)` 优先于全局默认；
- **批量写入防雪崩**：同批键叠加随机抖动，
  `TtlJitter::apply(3600)`（默认 ±10%，`ratio=0` 关闭）；
- **null 结果也写缓存**（短 TTL），防不存在 key 反复穿透；
- Redis 层的分组索引本地缓存 TTL（`index_cache_ttl`，默认 1 秒）目前
  **不在配置面内**：默认值已足够小，如需调整需手动构建 `RedisDriver`
  （维护者操作，见 consistency.md）。

## 缓存对象与安全（allowed_classes）

Redis 是信任边界（可能承载其它业务的写入方）。`RedisDriver` 默认
`allowed_classes=false`：白名单外的对象反序列化为 `__PHP_Incomplete_Class`，
读取按 miss 处理并记录日志——**防止 PHP 对象注入**。需要缓存对象时显式
配白名单；DTO 类多时不必逐个列举，可以按命名空间前缀通配（v0.9 新增），
也可以给类标 `#[Cacheable]` 自动收录（见下文「#[Cacheable] 属性自动收集」）：

```php
'cache' => [
    'redis' => [
        // 精确类名与通配前缀可以混用；通配条目以 * 结尾
        'allowed_classes' => [
            \DateTimeImmutable::class,
            'App\Dto\*',   // 命中 App\Dto\User、App\Dto\Order\Item 等，不必逐类列举
        ],
    ],
],
```

使用通配前缀时需要知道的语义：

- `App\Dto\*` 按**命名空间边界**匹配：放行 `App\Dto` 及其子命名空间，
  不会误伤仅共享前缀字符的类名（如 `App\DtoHelper`）。前缀带上命名空间
  分隔符 `\` 即可，也接受完全限定写法 `\App\Dto\*`，大小写不敏感。
- 裸 `"*"` 是非法配置（等于放行一切类）：配置装载时即抛
  `InvalidArgumentException`。想放行所有类请显式写 `allowed_classes => true`。
- 不含通配条目的配置（false / true / 纯精确类名列表）行为与配置写法
  完全一致，读取时零额外开销；只有含通配条目时，读取侧才会从缓存
  payload 里提取真实出现的对象类名再按前缀展开——展开只会把 payload
  里实际存在的类放行，不会引入新的实例化路径。
- v0.8 → v0.9 默认值从「放行一切」收紧为 `false` 的迁移背景，见
  [v0.9 迁移说明](../../guide/migration-v0.9)。

### #[Cacheable] 属性自动收集（v0.9 新增）

DTO 类多、又不想配白名单或通配时，给类标一个 `#[Cacheable]` 即可，
效果等价于把该类加进 `application.cache.redis.allowed_classes`：

```php
use kuiper\cache\attribute\Cacheable;

#[Cacheable]
class UserDto implements \JsonSerializable
{
    // ...
}
```

组件扫描发现标注类后，`CacheConfiguration` 装配 Redis 驱动时自动并入
白名单（与手动配置的合并语义见下）；标注类不会被注册为容器 Bean。

合并语义（手动配置 ∪ 扫描结果）：

| 手动 `allowed_classes` | 扫描到标注类 | 实际白名单 |
|---|---|---|
| 未配置 / `false` | 无 | `false`（默认不变） |
| 未配置 / `false` | 有 | 扫描类名（标个属性就不用配了） |
| 精确类名 / 通配数组 | 有 | 手动条目 ∪ 扫描类名 |
| `true` | 任意 | `true`（显式放行一切仍优先） |

使用限制（务必知晓）：

- **只覆盖 component_scan 注册的命名空间**：类必须位于
  `component_scan` 扫描路径内（`src/container.php` 的 `component_scan`
  配置，或自动配置声明的扫描命名空间）才会被发现。第三方包里未注册
  进扫描的类、以及 `DateTimeImmutable` 等无法标注 PHP 内置类，
  仍需手动配置。
- 未标注类的行为不变：默认 `allowed_classes=false` 时缓存对象按
  miss 处理并记录 warning。
- 嵌套对象须**逐层标注**：标注类里引用未标注类时，内层不在白名单，
  整条缓存读取降级为 miss + warning（弱类型属性走
  `__PHP_Incomplete_Class` 检测；typed property 下 PHP 直接抛错，
  两条路径都不会静默放行）。
- 标注类的元数据随 component_scan 缓存
  （`COMPONENT_SCAN_CACHE_*`）缓存；缓存基于文件 mtime 签名失效，
  新增/修改标注文件后下一次扫描即生效。

行为有集成测试固化
（`RedisDriverIntegrationTest::testObjectSerializationRespectsAllowedClasses`）。
L1 内存层（`CACHE_MEMORY_SERIALIZE=false` 时存原值不经反序列化）与
Swoole 共享内存表不经过这条白名单；给 L1（`Ephemeral`）显式配了
`allowed_classes` 列表时，通配语法同样生效。

### 文件缓存的白名单（多租户/共享目录收紧）

`FileDriver` 同样支持 `allowed_classes`（默认 `true`，保持「文件缓存用于
缓存对象」的既有行为）。文件目录被多个应用共享、或缓存内容可能被同机
其它用户触达时，可显式收紧：

```php
$driver = new FileDriver([
    'dir' => '/var/cache/my-app',
    'allowed_classes' => ['App\Dto\*'],  // 或 false / 精确类名列表
]);
```

条目合法性（空串、裸 `"*"`）在构造时即抛 `InvalidArgumentException`，
与 `RedisDriver` 一致；白名单外的对象不实例化（退化为
`__PHP_Incomplete_Class`）。注意 `application.cache.file` 配置节点同样接受
`allowed_classes` 键，值会原样传给驱动。

## 进阶组件的业务接入

以下组件**没有配置键也没有 Bean**：需要时手动构建，`\Redis` 连接直接
注入容器里的 `\Redis` Bean（协程环境下它已是连接池代理）。

**防击穿（热点 key 并发回源）**——用 `SingleFlightCache` 装饰注入的缓存，
回源次数从「进程数」收敛为 1（实测 8 进程 8 次 → 1 次）：

```php
use kuiper\cache\singleflight\SingleFlightCache;

$sf = new SingleFlightCache($this->cache, $this->redis);
$value = $sf->getOrCreate("hot/$id", fn () => $this->db->load($id), ttl: 60);
```

占位锁自带 TTL（持锁进程崩溃后自动过期，不会死锁）；等待超过
`maxWaitSeconds`（默认 5 秒）时自己回源兜底；未装 ext-redis 时退化为
普通 get→produce→set。Redis 抖动导致抢锁失败时按「没抢到锁」处理
（记录 warning 后等待持锁者，超时再自己回源），不会抛异常。

**原子计数 / 无锁读改写**——PSR-16 没有 CAS 原语，多进程 get→改→set
实测丢更新 76-79%（`CacheConcurrencyIntegrationTest` 反例），一律用
`AtomicCache`：

```php
use kuiper\cache\atomic\AtomicCache;
use kuiper\cache\atomic\TtlJitter;

$atomic = new AtomicCache($this->redis, 'my-app:atomic:');
$atomic->increment("views/$id", 1, ttl: 3600);   // 多进程零丢失

// 无锁累加：expected=null 表示「键必须不存在」
do {
    $current = $atomic->get('rank/score');
} while (!$atomic->compareAndSet('rank/score', $current, ($current ?? 0) + 1));
```

**TTL 抖动**（批量写入防雪崩）：`$cache->setMultiple($rows, TtlJitter::apply(3600))`。

## 常见误区

| 误区 | 正确做法 |
|---|---|
| 共享 Redis 不配 `CACHE_NAMESPACE` | 必配，否则整池清理会误删其它业务的键 |
| 用 `CACHE_IMPLEMENTATION=memory,redis` 又想配 `allowed_classes` | 现在可以直接同时用：简写里的 `redis` 只确保挂载，已配置的 `application.cache.redis` 子键原样保留 |
| 计数用 PSR-16 get→+1→set | 用 `AtomicCache::increment()`（PSR-16 路径多进程实测丢更新 76-79%） |
| 用普通键名指望「按前缀删除」 | 只有 `group.` 开头的分组键支持级联失效（`clear('group.users')`）；普通键精确删除 |
| 写入键名 `''`、`'/'`、`'//'` | `KeyValidator` 会抛 `InvalidArgumentException`（键必须至少含一个非空分段）。注意 `'user/'`、`'a//b'` 这类**含空分段**的键是合法的（空分段被跳过），不会被拒绝 |
| 缓存对象到 Redis 不配白名单 | `allowed_classes` 白名单（类多用 `'App\Dto\*'` 通配，或给类标 `#[Cacheable]`）；默认 false 时对象按 miss 处理（拿不到值） |
| 不存在的 key 每次都查库 | null 结果也写短 TTL 缓存（防穿透） |
| PSR-6 里 `set()` 之后 `isHit()` 还是 `false` | 正常：`CacheItem::set()` 只改内存值，不改命中状态（与 symfony/cache 一致），命中状态只反映驱动里的内容 |
| 批量写入同 TTL | `TtlJitter::apply()` 加抖动，防同批键同时过期的雪崩 |

## 维护者参考

驱动级组装细节（Composite 多级回填、分组键名哈希、`KeyValidator` 校验规则）、
失效广播的组件设计与语义边界、并发保证的实测依据，见
[跨进程一致性](./consistency)与[多级缓存](./multi-level-cache)、
[缓存驱动](./cache-drivers)。
