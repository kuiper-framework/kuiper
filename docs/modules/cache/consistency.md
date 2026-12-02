# 跨进程一致性（失效广播 / 单飞 / 原子操作）

## 概述

多级缓存的「本地层」（如进程内 `ArrayCache` L1、`RedisDriver` 的分组索引版本号
缓存）在多进程部署下存在脏读窗口：其它进程的删除与失效对本进程不可见，直到
本地 TTL 过期。Kuiper 提供**失效广播**（Redis pub/sub）、**单飞**（防击穿）与
**原子操作**（compare-and-set / 原子计数）三组机制，把它们分别压到毫秒级、
消除并发回源、消除并发读改写的丢更新。

这三组组件都是 **PSR-16 之外的扩展**（PSR 接口集没有对应原语），位于
`kuiper\cache\invalidation`、`kuiper\cache\singleflight` 与
`kuiper\cache\atomic` 命名空间。

## 失效广播（跨进程失效一致性）

### 问题

- 进程 B `delete($key)` 后，进程 A 的本地 L1（`ChainedCache` 的 `ArrayCache` 层）
  仍命中旧值，窗口 = L1 TTL（默认 60 秒）；
- `RedisDriver` 的分组索引版本号缓存在进程本地：进程 B `clear('group.x')` 递增
  Redis 索引后，进程 A 在本地缓存过期前仍用旧版本号拼键，读到已失效数据。

::: tip 删除是精确删除
`delete($key)`（PSR-16 `delete()`、PSR-6 `deleteItem()`）只删当前键，不会
连带删除同前缀的兄弟键；只有 `group.` 开头的分组键在 `clear()` 时通过递增
索引实现级联失效。广播的粒度因此是「精确键」或「分组」。
:::

### 机制

发布侧（`InvalidationBroadcaster`）：本进程删除/清组后广播失效消息；
订阅侧（`InvalidationSubscriber`）：常驻进程订阅通道，收到消息后只清理
**本进程的本地层**——实现 `LocalInvalidationInterface` 的层
（`ArrayCache`、`ChainedCache`）自动响应 `invalidateLocal()`；
`RedisDriver::invalidateLocalGroupIndex()` 清掉分组索引版本号缓存。

订阅回调**不触碰共享层**（如包装 Redis 的 `SimpleCache`）：共享层数据在本进程
删除时已删，订阅方再删会造成广播回环与失效风暴。

```php
use kuiper\cache\ChainedCache;
use kuiper\cache\invalidation\InvalidationBroadcaster;
use kuiper\cache\invalidation\InvalidationSubscriber;
use kuiper\cache\stash\driver\RedisDriver;

// 本地侧：ChainedCache 已实现 LocalInvalidationInterface
$cache = new ChainedCache([$arrayCache, $simpleCacheOverRedis]);

// 每个常驻进程一个订阅器（独立连接；断线自动指数退避重连）
$subscriber = new InvalidationSubscriber($subscribeRedis, 'my-app:cache:invalidate',
    function (array $payload) use ($cache, $redisDriver): void {
        foreach ($payload['keys'] ?? [] as $key) {
            $cache->invalidateLocal((string) $key);
        }
        foreach ($payload['groups'] ?? [] as $group) {
            $redisDriver->invalidateLocalGroupIndex((string) $group);
        }
        if (!empty($payload['all'])) {
            $cache->clearLocal();
        }
    });
// 在常驻 worker / 独立进程中运行（阻塞；Redis 抖动时优雅降级为本地 TTL 兜底）
$subscriber->run();

// 删除侧：删除后广播
$cache->delete('user/42');
$broadcaster = new InvalidationBroadcaster($publishRedis, 'my-app:cache:invalidate');
$broadcaster->invalidate(['user/42']);          // 键失效
$broadcaster->invalidateGroup(['group.users']); // 组失效
$broadcaster->invalidateAll();                  // 整池失效
```

### 语义与降级

- Redis pub/sub 是 **at-most-once**：订阅方掉线期间的消息会丢失。
  本地缓存 TTL 是最终兜底——广播只是把脏读窗口从「TTL 级」缩到「毫秒级」，
  两者互补，不提供强一致保证。
- publish / subscribe 失败不阻塞主读写路径：publish 失败按日志告警；
  订阅循环断线后按指数退避（1s → 30s 封顶）重连。

### 分组索引本地缓存的配置

`RedisDriver` 的分组索引版本号缓存 TTL 通过 `index_cache_ttl` 配置
（默认 **1 秒**，原实现硬编码 100 秒）：

```php
$driver = new RedisDriver([
    'redis' => $redis,
    'prefix' => 'my-app:',
    'index_cache_ttl' => 1,   // 0 = 禁用索引本地缓存（每次直读，一致性最强）
]);
```

同时，**写/删路径绕过索引本地缓存**（直读 Redis 索引拼当前最新版本键），
把「group clear 与并发写」的非线性化窗口从缓存 TTL 级缩到单次 RTT 级；
读路径仍走本地缓存。

## 单飞（防击穿）

热点 key 过期瞬间的并发回填（击穿）会让所有 miss 进程同时打到后端。
`SingleFlightCache::getOrCreate()` 用 **SETNX 占位 + 双检 + 等待重读** 保证
并发回源只发生一次（多进程成立；实测 8 进程并发回源次数从 8 降为 1）：

```php
use kuiper\cache\singleflight\SingleFlightCache;

$sf = new SingleFlightCache($psr16Cache, $redis);  // $redis 为 null 时降级为无单飞的 get→produce→set
$value = $sf->getOrCreate(
    'hot/key',
    fn () => loadFromDatabase(),  // 回源函数，只在需要时调用
    ttl: 60,
    maxWaitSeconds: 5.0,          // 等待占位进程写好的最长时间
);
```

- 占位锁自带 TTL（防死锁：持锁进程崩溃后锁自动过期），TTL 取
  `max(1, ceil(maxWaitSeconds)) + 1` 秒——必须覆盖最长等待窗口；
- 释放锁用 Lua 比对 token（只删自己的锁，不误删超时后被接管的新锁）；
- 等待超时后自己回源兜底（保证调用方拿到值，代价是多回源一次）；
- Redis 抖动导致抢锁失败时按「没抢到锁」处理：记录 warning，不抛异常，
  先等待持锁者最多 `maxWaitSeconds`，超时后自己回源。

`SingleFlightCache` 与 `AtomicCache` 都是 **PSR-16 之外的扩展组件**：没有配置键、
没有 Bean，需要时手动构建（`new SingleFlightCache($psr16Cache, $redis)`、
`new AtomicCache($redis, 'my-app:atomic:')`）。

## 原子操作（compare-and-set / 原子计数）

PSR-16 没有 CAS/原子递增原语，多进程「get → 改 → set」必然丢更新
（实测 8 进程 × 50 次丢约 76-79%）。`AtomicCache` 基于 Redis Lua 与原生命令：

```php
use kuiper\cache\atomic\AtomicCache;
use kuiper\cache\atomic\TtlJitter;

$atomic = new AtomicCache($redis, 'my-app:atomic:');

// 原子计数：多进程零丢失
$atomic->increment('requests/total', 1, ttl: 3600);

// 无锁累加（CAS 循环）：expected=null 表示「键必须不存在」
do {
    $current = $atomic->get('rank/score');
} while (!$atomic->compareAndSet('rank/score', $current, ($current ?? 0) + 1));

// TTL 抖动：批量写入叠加 ±10% 随机偏移，避免同批键同时过期（雪崩）
$cache->set($key, $value, TtlJitter::apply(3600));
```

::: warning 键空间隔离
`AtomicCache` 的键与 PSR-16 缓存的键空间**互相独立**：PSR-16 的值经过驱动
序列化包装，原子操作必须直接操作原生值才能在 Redis 侧保持原子。
计数器、分布式协调标记请存在 `AtomicCache` 的键空间里，与缓存条目分开。
:::

## 测试与语义固化

`tests/integration/cache/CacheConcurrencyIntegrationTest.php` 用真实多进程
（pcntl_fork 8 进程 + Redis 屏障）固化上述保证：

- 广播后本地 L1 快速失效、组索引广播后热进程重读 miss；
- 单飞并发回源次数 == 1（对照用例保留 PSR-16 裸路径全员回填的现状）；
- `increment` 与 CAS 循环在 8 进程并发下零丢失（对照用例保留丢更新 ~76% 的现状）。

引入新的失效/锁定机制时需同步更新这些用例的断言。
