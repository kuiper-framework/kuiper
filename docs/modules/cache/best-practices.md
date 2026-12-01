# 缓存使用最佳实践

本文沉淀 Kuiper 缓存模块在真实多进程集成测试与架构实现中的结论：如何选型组层、
设计键与 TTL、处理跨进程一致性、防击穿、原子操作与安全。行为描述与默认值均与
代码及 `tests/integration/cache/` 的实测用例一致（出处随文标注）。

机制细节见[跨进程一致性](./consistency)；配置项见[配置指南](./configuration)。

## 选型指引

| 场景 | 推荐组合 | 说明 |
|---|---|---|
| 单进程脚本 / CLI | `ArrayCache` 直接用 | 进程内内存，构造参数 `ttl=60`、`capacity=256` |
| Swoole 多 worker（同机） | `SwooleTableCache` | 基于 Swoole Table 跨 worker 共享，构造 `ttl=60, capacity=1024, size=512, allowedClasses=true`；共享内存天然无脏读窗口 |
| 单机多进程（无 Swoole） | `ChainedCache([ArrayCache, SimpleCache(池)])` | L1 进程内 + L2 共享；**必须处理跨进程失效**（见下文） |
| 常规 Web 应用 | 默认装配：`Composite(Ephemeral → FileDriver → RedisDriver)` + `CacheItemPool` + `SimpleCache` | 由 `CacheConfiguration` 按 `CACHE_MEMORY_ENABLED` / `CACHE_FILE_ENABLED` / `CACHE_REDIS_ENABLED` 自动装配，直接注入 `Psr\SimpleCache\CacheInterface` |
| 热点 key 高并发回源 | 上层包一层 `SingleFlightCache` | decorator，任意 PSR-16 实现可套（见[防击穿](#防击穿)） |
| 计数器 / 无锁协调 | `AtomicCache`（独立键空间） | 与缓存键空间分开（见[原子操作](#原子操作)） |

PSR-16 与 PSR-6 怎么选：

- 业务代码默认用 **PSR-16**（`SimpleCache` 门面）；`ArrayCache` / `ChainedCache` /
  `SwooleTableCache` 也是 PSR-16 实现。
- **PSR-6**（`CacheItemPool` + `CacheItem`）只在需要条目级精细控制时用：
  `expiresAt()` 绝对时间过期、tag 语义、deferred 批量提交（`saveDeferred()`/`commit()`）。
- 两层共享同一套驱动（Composite），混用没有额外成本。

## 键设计

- **合法性规则**（`KeyValidator`）：键按 `/` 拆分后必须至少包含一个非空分段——
  `''`、`'/'`、`'//'` 会被拒绝，抛
  `kuiper\cache\stash\InvalidArgumentException`（同时实现 PSR-6 / PSR-16 异常
  接口并继承原生 `\InvalidArgumentException`，三种 catch 写法都能捕获）。
  所有层（池、驱动、PSR-16 直接实现）统一校验。
- **命名空间**：Redis 驱动用 `prefix` 选项隔离（装配时来自 `CACHE_NAMESPACE`）。
  共享 Redis 实例时**必须配置前缀**——整池 `clear()` 按前缀扫描清理，
  无前缀时所有 32 位十六进制键都会被清掉。
- **分组前缀**（`group.` 开头）：`RedisDriver` 对以 `group.` 开头的键做
  层级版本化——`clear('group.users')` 递增该组索引版本号，同组子键
  （如 `group.users/alice`）因键名嵌入旧版本号而整组失联（级联失效）。
  分组是「一起失效」的单位，不是访问控制；组内键数量大时 clear 只有一次
  INCR 的成本。
- **普通键没有分组语义**：不以 `group.` 开头的键是精确键，`delete()` 只删
  单键，不支持按前缀级联（`CacheItemPool::deleteItem()` 也是精确删除）。

## TTL 策略

- **默认值**：`ArrayCache` / `SwooleTableCache` 构造 `ttl=60`；PSR-16 `set()`
  传 `null` 时各实现按自身默认解析（`ArrayCache::ttlSeconds()` 为
  `$ttl ?? 构造 ttl`）；PSR-6 条目未设过期即永久（`CacheItemPool` 可用
  `setDefaultTtl()` 注入默认 TTL）。
- **抖动防雪崩**：批量写入同 TTL 的键会同时过期，miss 洪峰全部打到后端。
  用 `TtlJitter::apply(ttl, ratio)` 给 TTL 叠加 ±ratio 的均匀随机偏移
  （默认 ±10%，`ratio=0` 关闭）：

  ```php
  use kuiper\cache\atomic\TtlJitter;

  $cache->setMultiple($rows, TtlJitter::apply(3600));
  ```

- **null 可缓存防穿透**：查询结果为 null 也应写缓存（短 TTL），
  避免不存在的 key 反复穿透到后端。`null` / `false` / `0` / `''` 等 falsy
  值跨层 roundtrip 正确（`RedisDriverIntegrationTest::testSerializedRoundTripForArraysAndFalsyValues`
  与 `ChainedCacheIntegrationTest::testFalsyValuesSurviveAcrossLayers` 固化）。
- **永久条目**（PSR-6 `expiresAt(null)` / expiration=`PHP_INT_MAX`）在
  Redis 侧写成不带 EX 的永久键，payload 内仍记录真实 expiration，
  读取侧按 expiration 判定（`RedisDriver` 对 int32 上限的处理）。

## 跨进程一致性（重点）

多进程部署时，本地 L1 是脏读的最大来源：**进程 B `delete()` 后，进程 A 的
`ArrayCache` L1 仍命中旧值，窗口 = L1 TTL（默认 60 秒）**；`RedisDriver`
分组索引版本号的进程本地缓存默认 1 秒（历史实现为 100 秒）。

### 场景化决策：要不要启动失效订阅

| 部署形态 | 建议 | 理由 |
|---|---|---|
| 单进程 / 无本地 L1（每请求直连 Redis） | **不需要**订阅 | 没有本地层就没有脏读窗口 |
| 多实例 + 使用本地 L1，业务能接受 TTL 级脏读 | 可以不启动 | 脏读窗口收敛为 L1 TTL；把 L1 TTL 调小是更便宜的方案 |
| 多实例 + 使用本地 L1，删除后必须尽快生效 | **启动订阅** | 广播把窗口缩到毫秒级（`InvalidationSubscriber`） |

订阅侧接线（完整示例见 [consistency.md](./consistency)）：

- 每个常驻进程一个 `InvalidationSubscriber`，回调只清本地层
  （`ChainedCache::invalidateLocal()` + `RedisDriver::invalidateLocalGroupIndex()`）；
- Swoole 下在**独立 worker 进程**运行 `run()`（阻塞订阅循环，断线指数退避
  重连 1s → 30s 封顶）；协程化封装时可利用 `subscribeOnce()` 自建事件循环；
- 进程关闭时调 `stop()` 退出循环；
- 删除侧：本进程 `delete()` / `clear(group)` 后调用
  `InvalidationBroadcaster::invalidate()/invalidateGroup()`。

### 语义边界

pub/sub 是 **at-most-once**：订阅方掉线窗口内的消息会丢（集成测试用重试
投递补偿这一竞态，见 `CacheConcurrencyIntegrationTest` 的广播用例）。
广播只是把脏读窗口从「TTL 级」缩到「毫秒级」，`index_cache_ttl`（默认 1 秒）
与 L1 TTL 是最终兜底——两者互补，**不构成强一致保证**。需要强一致失效时，
升级路径是 Redis Streams（消费组持久化消费，掉线期间的失效不丢）。

写路径已经绕过分组索引本地缓存直读（`RedisDriver` 的 storeData/delete），
「group clear 与并发写」的窗口为单次 RTT 级。

## 防击穿

热点 key 过期瞬间的并发回源（击穿）会让所有 miss 进程同时打到后端——
实测 8 进程并发回填 8 次（`CacheConcurrencyIntegrationTest::testExpiryHerdWithoutSingleFlight`）。
用 `SingleFlightCache::getOrCreate()` 收敛为 1 次：

```php
use kuiper\cache\singleflight\SingleFlightCache;

$sf = new SingleFlightCache($psr16Cache, $redis);
$value = $sf->getOrCreate(
    'hot/key',
    fn () => loadFromDatabase(),  // 只在需要回源时调用
    ttl: 60,
    maxWaitSeconds: 5.0,
);
```

- `maxWaitSeconds`：等待持锁进程写好的最长时间，占位锁 TTL 取
  `max(1, ceil(maxWaitSeconds)) + 1`——**持锁进程崩溃后锁自动过期**，不会死锁；
- 超时兜底：等待方自己回源（保证调用方拿到值，宁可多回源一次）；
- 未提供 `\Redis`（ext-redis 未安装）时**退化为 get→produce→set**：
  语义正确，但没有跨进程单飞，并发进程可能各自回源；
- `SingleFlightCache` 是 `CacheInterface` decorator，PSR-16 全接口可用，
  直接替换原缓存实例即可。

## 原子操作

**计数与读改写一律走 `AtomicCache`，不要用 PSR-16 的 get→改→set。**
反例数据（真实多进程实测）：8 进程 × 50 次 `get → +1 → set`，丢更新
66-79%（`CacheConcurrencyIntegrationTest::testConcurrentReadModifyWriteLosesUpdatesWithoutLock`，
多次连跑 66.2% / 69.0% / 76.2% / 77.5% / 78.8%）——PSR-16 没有 CAS 原语，
这不是 bug，是接口能力边界。

```php
use kuiper\cache\atomic\AtomicCache;

$atomic = new AtomicCache($redis, 'my-app:atomic:');

// 计数：INCRBY 与首次 EXPIRE 在同一 Lua 脚本内原子完成，
// 不存在「递增成功但过期未设置」的窗口
$atomic->increment('requests/total', 1, ttl: 3600);

// 无锁累加（CAS 循环）：expected=null 表示「键必须不存在」，
// get 未命中返回 null，恰好用于首次写入
do {
    $current = $atomic->get('rank/score');
} while (!$atomic->compareAndSet('rank/score', $current, ($current ?? 0) + 1));
```

- `compareAndSet` 的比对与写入在**同一个 Lua 脚本内**完成，多进程并发无
  交错窗口；值按 serialize 字节串比对，读写都必须走 `AtomicCache`；
- `expected=null` 且键存在时一定返回 false；键不存在时只有 `expected=null`
  能写入成功；
- **键空间隔离**：`AtomicCache` 的键与 PSR-16 缓存的键空间互相独立
  （PSR-16 值经驱动序列化包装，原子操作必须直操原生值才能保持原子）。
  计数器、分布式协调标记放这里，与缓存条目分开。

## 安全

- **反序列化白名单**：Redis 是信任边界（可能承载其它业务的写入方），
  `RedisDriver` 默认 `allowed_classes=false`——白名单外的对象反序列化为
  `__PHP_Incomplete_Class`，读取时按 miss 处理并记录日志，**防止 PHP 对象
  注入（POP 链）**。需要缓存对象时显式配白名单：

  ```php
  new RedisDriver([
      'redis' => $redis,
      'prefix' => 'my-app:',
      'allowed_classes' => [\DateTimeImmutable::class, AppUserDto::class],
  ]);
  ```

  白名单行为有集成测试固化
  （`RedisDriverIntegrationTest::testObjectSerializationRespectsAllowedClasses`）。
- `Composite` / `RedisDriver` 的读写失败降级与 `__PHP_Incomplete_Class`
  告警都依赖 logger 才可见：装配时注入 logger（`CacheConfiguration` 已处理）。
- Swoole 共享内存的 `SwooleTableCache` 构造默认 `allowedClasses=true`——
  同机 worker 是信任边界内，风险与 Redis 不同；不缓存不可信来源的对象。

## 已知限制

- `RedisDriver` 仅支持 **ext-redis 的 `\Redis` 连接**；predis 与集群连接
  不支持（构造时直接抛 `InvalidArgumentException`），`RedisFactory` 按
  `REDIS_HOST/PORT/PASSWORD/DATABASE` 装配原生连接。
- **PSR-16 没有 CAS / 原子 RMW**：接口能力边界，需要原子性走 `AtomicCache`。
- **pub/sub 非持久**（at-most-once）：失效广播不承诺送达，掉线窗口靠
  `index_cache_ttl` / L1 TTL 兜底；强一致需求走 Redis Streams 升级。
- `ChainedCache` **不回填**：L2 命中不会写回 L1（设计语义，用例
  `testNoBackfillIsDocumentedBehaviour` 固化）；驱动级 `Composite` 有 miss
  回填，两者语义不同，选型时注意。

## 反模式清单（Do / Don't）

| Don't ❌ | Do ✅ | 出处 |
|---|---|---|
| 多进程下用 PSR-16 get→改→set 做计数 | `AtomicCache::increment()` 或 CAS 循环 | 丢更新实测 66-79%（`CacheConcurrencyIntegrationTest`） |
| 多实例 + 本地 L1 却不处理跨进程失效 | 启动 `InvalidationSubscriber`，或把 L1 TTL 调小接受窗口 | L1 脏读窗口 = TTL（广播用例对照） |
| 共享 Redis 不配 namespace 前缀 | 必配 `prefix`（`CACHE_NAMESPACE`），否则整池 clear 会误删他人键 | `RedisDriver::clearAll()` 按前缀扫描 |
| 缓存对象到 Redis 不配 `allowed_classes` | 显式白名单；默认 false 防对象注入 | `testObjectSerializationRespectsAllowedClasses` |
| 批量写入同 TTL 不加抖动 | `TtlJitter::apply()` ±10% | 雪崩风险（jitter 无强制机制，靠约定） |
| 热点 key 裸用 get+set 回源 | `SingleFlightCache::getOrCreate()` | 8 进程回填 8 次 vs 1 次（herd 对照用例） |
| 把计数器存进 PSR-16 缓存键空间 | 用 `AtomicCache` 的独立键空间 | 序列化包装破坏原子性（`AtomicCache` phpdoc） |
| 用不存在的分组前缀做「前缀删除」 | 分组以 `group.` 开头才生效；普通键精确删除 | `RedisDriver::isGroupKey()` |
| 缓存键 `''`、`'/'` 或空分段拼接结果 | 动态拼键后校验非空分段 | `KeyValidator`（PSR-16/PSR-6 键校验测试） |
