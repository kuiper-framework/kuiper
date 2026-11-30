# Cache 模块剩余问题清单

**创建日期**: 2026-01-09
**相关审查**: [001-cache.md](001-cache.md)
**已修复**: 7 个关键问题

---

## 📋 剩余问题概览

**总问题数**: 20 个
**已修复**: 7 个 (35%)
**剩余问题**: 13 个 (65%)

---

## 🔴 阻塞发布问题 (1个)

### #5 CacheItemPool 未实现延迟保存功能
**位置**: [src/cache/stash/CacheItemPool.php:92-100](../src/cache/stash/CacheItemPool.php#L92-L100)

**严重性**: 🔴 阻塞发布
**工作量**: ⭐⭐⭐ (需要较大重构)

**问题描述**:
- PSR-6 规范要求 `saveDeferred()` 批量保存，`commit()` 时才写入存储
- 当前实现将 `saveDeferred` 当作立即保存
- `commit()` 总是返回 true，即使没有保存任何项目
- 无法利用批量操作优化性能
- `SimpleCache::setMultiple()` 的优化失效

**当前实现**:
```php
public function saveDeferred(CacheItemInterface $item): bool
{
    return $this->save($item);  // ❌ 直接调用 save
}

public function commit(): bool
{
    return true;  // ❌ 总是返回 true，什么都不做
}
```

**建议修复**:
需要实现延迟保存队列：
```php
class CacheItemPool implements CacheItemPoolInterface
{
    private array $deferredItems = [];

    public function saveDeferred(CacheItemInterface $item): bool
    {
        $this->deferredItems[] = $item;
        return true;
    }

    public function commit(): bool
    {
        $success = true;
        foreach ($this->deferredItems as $item) {
            $success = $this->save($item) && $success;
        }
        $this->deferredItems = [];
        return $success;
    }
}
```

**影响**:
- 性能提升：批量写入减少网络往返
- 符合 PSR-6 规范要求
- 提高批量操作效率

**优先级**: 🔴 高（阻塞发布）

---

## 🟡 重要问题 (1个)

### #8 RedisFactory 错误抑制过度使用
**位置**: [src/cache/RedisFactory.php:167](../src/cache/RedisFactory.php#L167)

**严重性**: 🟡 应该修复
**工作量**: ⭐⭐ (中等)

**问题描述**:
- 使用 `@` 抑制所有错误，难以调试
- 隐藏了潜在的问题（配置错误、网络问题）
- 同样的问题在 [RedisFactory.php:169-173](../src/cache/RedisFactory.php#L169-L173)

**当前实现**:
```php
@$redis->{$connect}($host, $port, $params['timeout'], ...);
```

**建议修复**:
```php
try {
    $redis->{$connect}($host, $port, $params['timeout'], ...);
} catch (\RedisException $e) {
    throw new \InvalidArgumentException(
        sprintf('Redis connection "%s" failed: %s', $dsn, $e->getMessage()),
        0,
        $e
    );
}
```

**影响**:
- 改善错误诊断能力
- 便于问题排查
- 提高代码可维护性

**优先级**: 🟡 中（应该修复）

---

## 🟢 代码优化建议 (4个)

### #11 ArrayCache 类型提示不完整
**位置**: [src/cache/ArrayCache.php:28-40](../src/cache/ArrayCache.php#L28-L40)

**严重性**: 🟢 代码质量
**工作量**: ⭐ (简单)

**问题描述**:
- PHP 8.1+ 应使用 `callable` 类型提示而非 PHPDoc
- `callable|string` 允许字符串，但直接赋值给 `$timeFactory` 属性

**当前实现**:
```php
/**
 * @var callable
 */
private $timeFactory;

public function __construct(
    private readonly int $ttl = 60,
    private readonly int $capacity = 256,
    private readonly float $fillRate = 0.6,
    callable|string $timeFactory = 'time',
) {
    $this->timeFactory = $timeFactory;  // ❌ 类型不匹配
}
```

**建议修复**:
```php
private readonly callable $timeFactory;

public function __construct(
    private readonly int $ttl = 60,
    private readonly int $capacity = 256,
    private readonly float $fillRate = 0.6,
    ?callable $timeFactory = null,
) {
    $this->timeFactory = $timeFactory ?? 'time';
}
```

**优先级**: 🟢 低（代码质量）

---

### #12 SimpleCache 重复的参数验证
**位置**: [src/cache/SimpleCache.php:71-88](../src/cache/SimpleCache.php#L71-L88) 和 [SimpleCache.php:115-124](../src/cache/SimpleCache.php#L115-L124)

**严重性**: 🟢 代码质量
**工作量**: ⭐ (简单)

**问题描述**:
- `getMultiple()` 和 `deleteMultiple()` 方法有相同的参数验证逻辑
- 代码重复

**建议修复**:
提取为私有方法：
```php
private function normalizeKeys(iterable $keys): array
{
    if ($keys instanceof \Traversable) {
        return iterator_to_array($keys, false);
    }
    if (!\is_array($keys)) {
        throw new \InvalidArgumentException(sprintf(
            'Cache keys must be array or Traversable, "%s" given.',
            get_debug_type($keys)
        ));
    }
    return $keys;
}
```

**优先级**: 🟢 低（代码质量）

---

### #13 CacheItem 魔术数字重复
**位置**: [src/cache/stash/CacheItem.php:20](../src/cache/stash/CacheItem.php#L20) 和 [src/cache/stash/CacheItemPool.php:30](../src/cache/stash/CacheItemPool.php#L30)

**严重性**: 🟢 代码质量
**工作量**: ⭐ (简单)

**问题描述**:
- `CacheItem` 定义了 `DEFAULT_TTL = 300`
- `CacheItemPool` 也定义了相同的默认值（300）
- 常量重复，不统一

**建议修复**:
统一使用一个配置类或常量：
```php
// 在 CacheItemInterface 中定义
interface CacheItemConstants
{
    public const DEFAULT_TTL = 300;
}
```

**优先级**: 🟢 低（代码质量）

---

### #14 RedisDriver 复杂逻辑缺乏文档
**位置**: [src/cache/stash/driver/RedisDriver.php:97-130](../src/cache/stash/driver/RedisDriver.php#L97-L130)

**严重性**: 🟢 可维护性
**工作量**: ⭐⭐ (中等)

**问题描述**:
- `makeKeyString()` 方法有 90+ 行复杂逻辑
- 层级化存储、索引机制、MD5 哈希的设计意图不清晰
- 注释说明 "优化：对于一级 key 不做索引"，但未说明原因

**当前实现**:
```php
protected function makeKeyString(string $key, bool $path = false): string
{
    // 90+ 行复杂逻辑
}
```

**建议修复**:
添加详细的设计文档或更多注释：
```php
/**
 * 生成层级化的 Redis 键
 *
 * 设计说明：
 * 1. 层级化存储：使用 ::: 分隔层级（例如：cache:::name:::sub）
 * 2. 索引机制：每个层级都有对应的索引键（:pathdb::cache:::name）
 * 3. MD5 哈希：最终的键名使用 MD5 避免冲突和键名过长
 * 4. 一级 key 优化：对于一级 key（无 / 分隔）直接 MD5，不创建索引
 *
 * 为什么一级 key 不做索引？
 * - 一级 key 不需要支持级联删除（delete(key/sub)）
 * - 减少内存占用（无需存储额外的索引键）
 * - 提高性能（减少一次 Redis 查询）
 *
 * @param string $key 原始键名（例如：'path/to/key'）
 * @param bool $path 是否返回路径键（用于索引）
 * @return string 最终的 Redis 键
 */
protected function makeKeyString(string $key, bool $path = false): string
{
    // ...
}
```

**优先级**: 🟢 低（可维护性）

---

## 🧪 测试补充 (1个)

### #15 缺少单元测试
**位置**: 整个 cache 模块

**严重性**: 🟡 重要
**工作量**: ⭐⭐⭐⭐ (较大)

**问题描述**:
- 原本 `tests/` 目录下没有 cache 相关测试文件
- 无法验证边界情况、错误处理、并发场景等
- **已补充**: 基础测试 `tests/cache/CacheFixesTest.php` (9个测试用例)

**仍需补充的测试**:

#### 功能测试
- ✅ 基本 CRUD 操作（已有部分）
- ✅ TTL 过期机制（已有部分）
- ❌ 批量操作完整测试
- ❌ 容量限制和清理策略测试
- ❌ 多级缓存同步测试

#### 边界测试
- ✅ 缓存 null、false、0、空字符串（已有）
- ❌ 空键、特殊字符键
- ❌ 负 TTL、零 TTL
- ❌ 超大容量测试

#### 错误测试
- ❌ 序列化/反序列化失败
- ❌ Redis 连接失败
- ❌ 无效的缓存键
- ❌ 并发写入冲突

#### 性能测试
- ❌ 大量读写性能测试
- ❌ 批量操作性能对比
- ❌ 内存占用测试
- ❌ Swoole 协程环境下的并发性能

**优先级**: 🟡 中（重要但不紧急）

---

## 💡 改进建议 (5个)

### #16 性能优化 - 批量操作支持
**位置**: [src/cache/ArrayCache.php:115-123](../src/cache/ArrayCache.php#L115-L123)

**严重性**: 💡 性能改进
**工作量**: ⭐⭐ (中等)

**问题描述**:
`getMultiple()` 逐个调用 `get()`，可以优化为真正的批量操作

**当前实现**:
```php
public function getMultiple($keys, $default = null): iterable
{
    $values = [];
    foreach ($keys as $key) {
        $values[] = $this->get($key, $default);  // ❌ 逐个调用
    }
    return $values;
}
```

**建议优化**:
```php
public function getMultiple($keys, $default = null): iterable
{
    $values = [];
    $now = $this->currentTime();
    foreach ($keys as $key) {
        if (array_key_exists($key, $this->values)) {
            $result = $this->values[$key];
            if ($now < $result[self::KEY_EXPIRE]) {
                $values[$key] = $result[self::KEY_DATA];
                continue;
            }
        }
        $values[$key] = $default;
    }
    return $values;
}
```

**优先级**: 💡 低（性能改进）

---

### #17 日志支持不完整
**位置**: [src/cache/stash/CacheItemPool.php:24-26](../src/cache/stash/CacheItemPool.php#L24-L26)

**严重性**: 💡 功能增强
**工作量**: ⭐⭐ (中等)

**问题描述**:
- 虽然 `CacheItemPool` 实现了 `LoggerAwareInterface`
- 但代码中未实际使用日志
- 无法追踪缓存命中/未命中、错误等

**建议实现**:
```php
public function getItem(string $key): CacheItemInterface
{
    $item = new $this->itemClass($key, $this->driver);
    $item->expiresAfter($this->defaultTtl);

    // 记录缓存访问
    if ($this->logger) {
        $this->logger->debug('Cache item retrieved', ['key' => $key]);
    }

    return $item;
}

public function save(CacheItemInterface $item): bool
{
    $result = $item->save();

    if ($this->logger) {
        $this->logger->info('Cache item saved', [
            'key' => $item->getKey(),
            'success' => $result
        ]);
    }

    return $result;
}
```

**优先级**: 💡 低（功能增强）

---

### #18 RedisFactory DSN 解析复杂
**位置**: [src/cache/RedisFactory.php:68-141](../src/cache/RedisFactory.php#L68-L141)

**严重性**: 💡 可维护性
**工作量**: ⭐⭐⭐ (较大)

**问题描述**:
- 200+ 行的 DSN 解析逻辑
- 难以维护和测试
- 职责不清晰

**建议重构**:
提取为独立的 `RedisDsnParser` 类：
```php
class RedisDsnParser
{
    public function parse(string $dsn): RedisConnectionConfig
    {
        // 解析逻辑
    }
}

class RedisFactory
{
    public static function createConnection(string $dsn, array $options = [])
    {
        $config = RedisDsnParser::parse($dsn);
        // 创建连接
    }
}
```

**优先级**: 💡 低（可维护性）

---

### #19 缺少缓存统计功能

**严重性**: 💡 功能增强
**工作量**: ⭐⭐⭐ (较大)

**建议实现**:
```php
interface CacheStatisticsInterface
{
    public function getHits(): int;
    public function getMisses(): int;
    public function getHitRate(): float;
    public function getReadCount(): int;
    public function getWriteCount(): int;
    public function getAverageLatency(): float;
    public function reset(): void;
}
```

**优先级**: 💡 低（功能增强）

---

### #20 缺少缓存预热功能

**严重性**: 💡 功能增强
**工作量**: ⭐⭐ (中等)

**建议实现**:
```php
interface CacheWarmerInterface
{
    /**
     * 预热缓存（批量加载）
     * @param iterable $keys 需要预热的键列表
     * @param callable $loader 数据加载回调
     */
    public function warmUp(iterable $keys, callable $loader): void;
}
```

**优先级**: 💡 低（功能增强）

---

## 📊 问题统计

### 按严重性分类

| 严重性 | 数量 | 占比 |
|--------|------|------|
| 🔴 阻塞发布 | 1 | 7.7% |
| 🟡 重要 | 2 | 15.4% |
| 🟢 代码质量 | 4 | 30.8% |
| 💡 改进建议 | 5 | 38.5% |
| 🧪 测试补充 | 1 | 7.7% |

### 按工作量分类

| 工作量 | 数量 | 说明 |
|--------|------|------|
| ⭐ 简单 | 4 | #11, #12, #13, #14 (部分) |
| ⭐⭐ 中等 | 5 | #8, #14, #16, #17, #20 |
| ⭐⭐⭐ 较大 | 3 | #5, #15, #18 |
| ⭐⭐⭐⭐ 很大 | 1 | #15 (完整测试套件) |

### 修复优先级

**高优先级** (建议立即修复):
1. #5 CacheItemPool 延迟保存实现
2. #8 RedisFactory 错误抑制优化

**中优先级** (逐步改进):
3. #15 补充单元测试
4. #11-14 代码质量优化

**低优先级** (功能增强):
5. #16-20 性能和功能改进

---

## 🎯 修复建议路线图

### 第一阶段（关键功能）
- ✅ 修复 7 个安全和正确性问题
- ⏳ 实现 #5 延迟保存功能
- ⏳ 优化 #8 错误处理

### 第二阶段（代码质量）
- ⏳ #11-14 代码质量优化
- ⏳ #15 补充核心测试用例

### 第三阶段（功能增强）
- ⏳ #16-20 性能和功能改进
- ⏳ 完整测试覆盖

---

## 📝 总结

**已完成**:
- ✅ 修复 7 个关键问题（35%）
- ✅ 安全性大幅提升
- ✅ 正确性显著改善

**待完成**:
- 13 个问题（65%）
- 1 个阻塞发布问题
- 2 个重要问题
- 10 个优化和改进

**建议**:
1. 优先完成 #5 和 #8（阻塞发布）
2. 逐步补充测试用例（#15）
3. 根据实际需求决定是否实现其他改进
