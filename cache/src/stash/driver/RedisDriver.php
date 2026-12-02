<?php

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace kuiper\cache\stash\driver;

use kuiper\cache\ArrayCache;
use kuiper\cache\stash\AllowedClassesResolver;
use kuiper\cache\stash\KeyValidator;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Redis;

class RedisDriver extends AbstractDriver implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    public const GROUP_KEY_PREFIX = 'group.';

    /**
     * Redis SETEX 的 TTL 上限（秒）：Redis 用 int32 承载 EX，
     * 超过 2147483647 会报 "invalid expire time" 并让写入失败.
     */
    private const MAX_SETEX_TTL = 2147483647;

    private \Redis $redis;

    private string $prefix = '';
    private ArrayCache $keyCache;

    /**
     * 分组索引版本号本地缓存的 TTL（秒）.
     *
     * 跨进程失效广播（kuiper\cache\invalidation）把脏读窗口从 TTL 级
     * 缩到毫秒级；广播丢失（pub/sub at-most-once、订阅掉线）时由本 TTL
     * 兜底。默认 1 秒：足够吸收正常读写热点，又把「订阅不可用」时的
     * 脏读窗口限制在秒级。
     */
    private int $indexCacheTtl = 1;

    /**
     * @var bool|list<string> 允许反序列化的类。
     *                        Redis 是信任边界（可能承载其它业务的写入方），默认 false 防止
     *                        任意类实例化（PHP 对象注入 / POP 链）；需要存对象时显式配置白名单。
     *                        列表元素可为精确类名，或以 "*" 结尾的通配命名空间前缀
     *                        （如 "App\Dto\*"，见 {@see AllowedClassesResolver}）
     */
    private bool|array $allowedClasses = false;

    protected function setOptions(array $options = []): void
    {
        if (!isset($options['redis'])) {
            throw new \InvalidArgumentException('redis is required');
        }
        $redis = $options['redis'];
        // 目前仅支持 ext-redis 的 \Redis 连接；predis 客户端需要适配
        // ClientInterface 才能接入（见 suggest 配置），集群连接请自行装配
        if (!$redis instanceof \Redis) {
            throw new \InvalidArgumentException(sprintf('redis option must be an instance of %s, got %s (predis and cluster connections are not supported)', \Redis::class, get_debug_type($redis)));
        }
        $this->redis = $redis;
        $prefix = $options['prefix'] ?? '';
        $this->prefix = is_string($prefix) ? $prefix : '';
        $allowedClasses = $options['allowed_classes'] ?? false;
        if (is_array($allowedClasses)) {
            // list 写法取值（类名列表）；map 写法 ['Foo' => true] 取键名
            // （原实现 array_filter('is_string') 会把 map 写法解析成空数组）
            $this->allowedClasses = array_is_list($allowedClasses)
                ? array_values(array_filter($allowedClasses, 'is_string'))
                : array_keys($allowedClasses);
            // 配置错误（裸 "*"、空条目）在装配期失败，而不是每次读取时
            // 被 getData 的异常兜底吞成 miss（用户无从发现配置写错）
            AllowedClassesResolver::assertValidEntries($this->allowedClasses);
        } else {
            $this->allowedClasses = true === $allowedClasses;
        }
        $indexCacheTtl = $options['index_cache_ttl'] ?? $this->indexCacheTtl;
        if (is_numeric($indexCacheTtl)) {
            // 0 表示禁用索引本地缓存（每次直读 Redis 索引键，一致性最强）
            $this->indexCacheTtl = max(0, (int) $indexCacheTtl);
        }
        // 分组索引版本号的本地缓存：TTL 由 index_cache_ttl 决定（默认 1 秒，
        // 见 $indexCacheTtl 属性注释），容量保持默认 256
        $this->keyCache = new ArrayCache(ttl: $this->indexCacheTtl);
    }

    /**
     * 失效本进程缓存的分组索引版本号（跨进程失效广播的本地侧）.
     *
     * 订阅方收到 group 失效消息后调用：清掉 keyCache 里该组路径的旧版本号，
     * 下次拼键直读 Redis 索引。$groupKey 为组键名（如 'group.users'），
     * 传空（''/null）时清空全部索引缓存（配合整池失效）.
     */
    public function invalidateLocalGroupIndex(?string $groupKey = null): void
    {
        if (null === $groupKey || '' === $groupKey) {
            $this->keyCache->clear();

            return;
        }
        if (!$this->isGroupKey($groupKey)) {
            $groupKey = self::GROUP_KEY_PREFIX.$groupKey;
        }
        $this->keyCache->delete($this->makeKeyString($groupKey, true));
    }

    public function getData(string $key): array
    {
        $this->assertValidKey($key);
        try {
            $data = $this->redis->get($this->makeKeyString($key));
        } catch (\Throwable $e) {
            // 读失败与写失败策略一致：按 miss 处理并记录日志，
            // 而不是把 RedisException 直接抛给业务调用方
            if ($this->logger) {
                $this->logger->warning('Redis cache read failed', [
                    'key' => $key,
                    'error' => $e->getMessage(),
                ]);
            }

            return [];
        }
        if (!is_string($data)) {
            return [];
        }

        try {
            // 反序列化失败（损坏数据或 __wakeup 抛异常）按 miss 处理并记录日志。
            // 白名单含通配条目时由 resolver 扫描 payload 展开成精确类名
            // （PHP 原生 unserialize 不支持通配）；false/true/纯精确列表原样透传，
            // 行为与此前完全一致
            $unserialized = @unserialize($data, ['allowed_classes' => AllowedClassesResolver::resolve($data, $this->allowedClasses)]);
        } catch (\Throwable $e) {
            if ($this->logger) {
                $this->logger->warning('Redis cache unserialize failed', [
                    'key' => $key,
                    'error' => $e->getMessage(),
                ]);
            }

            return [];
        }

        if (!is_array($unserialized)) {
            return [];
        }

        // allowed_classes=false（或白名单外）时，对象会反序列化成
        // __PHP_Incomplete_Class（含嵌套在数组里的实例）。这类条目对外毫无
        // 用处：值是不可读的哑对象，还可能被误当数组使用。按 miss 处理并
        // 记录日志，提示调用方配置 allowed_classes 白名单。
        if (self::containsIncompleteClass($unserialized)) {
            if ($this->logger) {
                $this->logger->warning('Redis cache entry contains __PHP_Incomplete_Class (object was written without an allowed_classes whitelist); treating as a cache miss', [
                    'key' => $key,
                ]);
            }

            return [];
        }

        return $unserialized;
    }

    public function storeData(string $key, mixed $data, int $expiration): bool
    {
        $this->assertValidKey($key);
        try {
            $store = serialize(['data' => $data, 'expiration' => $expiration]);
            $ttl = $expiration - time();

            if ($ttl < 1) {
                // 条目的过期时间已经过去（例如 expiresAfter(0)、expiresAt(过去的时间)）：
                // Redis 不接受 <=0 的 TTL（会被当成永久键），且条目必须立即失效。
                // 这里删除同键上可能残留的旧值，避免旧值继续可读（陈旧命中），
                // 然后返回 true —— 池中状态已与「条目已过期」的语义一致，
                // 也满足 PSR-16 set(ttl=0) 必须返回 true 的约定。
                $this->redis->del($this->makeKeyString($key, false, $this->isGroupKey($key)));

                return true;
            }

            if ($ttl > self::MAX_SETEX_TTL) {
                // 永久条目（PSR-6：未设置过期时间时 CacheItem 传入 PHP_INT_MAX）
                // 不能走 SETEX：Redis 的 EX 用 int32 承载，超过上限会报
                // "invalid expire time" 并让整条写入失败。改用不带 EX 的 SET：
                // Redis 侧是永久键，payload 里仍记录真实 expiration，
                // 读取侧按 expiration 判定过期，语义不变。
                $written = $this->redis->set($this->makeKeyString($key, false, $this->isGroupKey($key)), $store);
                if (false === $written) {
                    $this->logWriteFailure($key, 'set');

                    return false;
                }

                return true;
            }

            $written = $this->redis->setex($this->makeKeyString($key, false, $this->isGroupKey($key)), $ttl, $store);
            if (false === $written) {
                $this->logWriteFailure($key, 'setex');

                return false;
            }

            return true;
        } catch (\Throwable $e) {
            // 序列化或 Redis 操作失败
            $this->logWriteFailure($key, $e->getMessage());

            return false;
        }
    }

    /**
     * 精确删除单个键（不做分组级联失效，级联失效属于 clear() 的键树语义）.
     *
     * 删除不存在的键也算成功：PSR-16 规定 delete() 对不存在的键必须返回 true
     * （删除操作的目标是「键不存在」这个状态，已达成即成功）。
     */
    public function delete(string $key): bool
    {
        $this->assertValidKey($key);

        try {
            $deleted = $this->redis->del($this->makeKeyString($key, false, $this->isGroupKey($key)));
        } catch (\Throwable $e) {
            if ($this->logger) {
                $this->logger->warning('Redis cache delete failed', [
                    'key' => $key,
                    'error' => $e->getMessage(),
                ]);
            }

            return false;
        }

        if (0 === (int) $deleted && $this->logger) {
            // 键不存在不是错误，但对「删了没删掉」的排查有价值
            $this->logger->debug('Redis cache delete target did not exist', [
                'key' => $key,
            ]);
        }

        return true;
    }

    public function clear(?string $key = null): bool
    {
        if (is_null($key)) {
            return $this->clearAll();
        }

        $this->assertValidKey($key);
        $redis = $this->redis;
        $keyReal = $this->makeKeyString($key);
        $redis->del($keyReal); // remove direct item.
        if ($this->isGroupKey($key)) {
            $keyString = $this->makeKeyString($key, true);
            $this->keyCache->delete($keyString);
            $redis->incr($keyString); // increment index for children items
        }

        return true;
    }

    public function purge(): bool
    {
        return true;
    }

    /**
     * 清空整个缓存池（PSR-6 的 clear() 语义）.
     *
     * 数据键被 md5 化，无法反推原始键名，因此按本驱动写出的键形态扫描清理：
     * 本驱动写出的所有 Redis 键都是 prefix + 32 位十六进制（md5 输出），
     * 既包括数据键，也包括分组索引键（:pathdb::），一并删除即可整体失效。
     *
     * 注意：prefix 为空（未配置 namespace）时，任何 32 位十六进制的键都属于本驱动，
     * 若 Redis 同时承载其它业务请务必配置 namespace 前缀隔离，避免误删。
     */
    private function clearAll(): bool
    {
        $pattern = addcslashes($this->prefix, '*?[]\\').'*';
        $iterator = null;
        do {
            $keys = $this->redis->scan($iterator, $pattern, 1000);
            if (false === $keys) {
                break;
            }
            foreach ($keys as $key) {
                if (!is_string($key)) {
                    continue;
                }
                if ($this->isDriverKey($key)) {
                    $this->redis->del($key);
                }
            }
        } while (0 !== (int) $iterator);
        // 分组索引键已被删除，本地索引缓存不能复用旧版本号
        $this->keyCache->clear();

        return true;
    }

    private function isDriverKey(string $key): bool
    {
        if (!str_starts_with($key, $this->prefix)) {
            return false;
        }

        return 1 === preg_match('/\A[0-9a-f]{32}\z/', substr($key, strlen($this->prefix)));
    }

    /**
     * 生成 Redis 键名.
     *
     * 键名规则（prefix 为空时省略）：
     *
     * 1. 普通键（不以 "group." 开头）：prefix . md5(各分段 md5 用 '_' 拼接)。
     *    每段都参与计算；单段键的拼接结果就是该段本身，键名与历史版本一致。
     *    普通键不写入索引键，也不支持级联失效。
     *
     * 2. 分组键（以 "group." 开头）：层级化键名，每层追加
     *    md5 的段名和该层的索引版本：'cache:::<段1>_<索引1>:::<段2>_<索引2>:::…'。
     *    索引版本取自索引键 prefix . md5(':pathdb::cache:::' . <已处理层级>)，
     *    clear() 递增索引版本即可让整组子键一次性失效（级联失效）。
     *
     * @param string $key  原始键名（例如：'path/to/key'）
     * @param bool   $path 是否返回路径键（用于索引），默认返回数据键
     *
     * @return string 最终的 Redis 键
     *
     * 示例（prefix 为空时省略 prefix）：
     * - makeKeyString('simple')         → prefix . md5(md5('simple'))
     * - makeKeyString('path/to/key')    → prefix . md5(md5('path')_md5('to')_md5('key'))
     * - makeKeyString('group.foo')      → prefix . md5('cache:::' . md5('group.foo') . '_:::')
     * - makeKeyString('group.foo', true) → prefix . md5(':pathdb::cache:::' . md5('group.foo'))
     */
    protected function makeKeyString(string $key, bool $path = false, bool $bypassIndexCache = false): string
    {
        $keyString = 'cache:::';
        $pathKey = ':pathdb::';
        $nodeList = self::hashKeySegments($key);
        if (!$path && !$this->isGroupKey($key)) {
            // 普通键：全部分段都参与键名计算，避免 'a/b' 与 'a'（同首段键）映射到同一个 Redis 键。
            // 分段是定长的 md5 十六进制串（段首可能带 '@' 标记），用 '_' 拼接不会产生歧义；
            // 单段键的拼接结果就是该段本身，键名与历史完全一致，已有缓存不会失效。
            return $this->prefix.md5(implode('_', $nodeList));
        }

        $redis = $this->redis;
        foreach ($nodeList as $i => $name) {
            // a. cache:::name
            // b. cache:::name0:::sub
            $keyString .= $name;

            // a. :pathdb::cache:::name
            // b. :pathdb::cache:::name0:::sub
            $pathKey = ':pathdb::'.$keyString;
            $pathKey = $this->prefix.md5($pathKey);

            // bypass：写/删路径直读索引（不经过本地缓存），保证拼出的是
            // 当前最新版本——收窄「group clear 与并发写」的非线性窗口；
            // 读路径仍走本地缓存（广播失效 + index_cache_ttl 兜底）
            if (!$bypassIndexCache && $this->keyCache->has($pathKey)) {
                $index = $this->keyCache->get($pathKey);
            } else {
                $index = $redis->get($pathKey);
                if (!$bypassIndexCache) {
                    $this->keyCache->set($pathKey, $index);
                }
            }

            // a. cache:::name0:::
            // b. cache:::name0:::sub1:::
            $keyString .= '_'.(is_scalar($index) ? (string) $index : '').':::';
        }

        return $path ? $pathKey : $this->prefix.md5($keyString);
    }

    /**
     * 内部使用的键分段哈希（md5，保留 '@' 前缀标记）.
     *
     * @return array<int, string>
     */
    private static function hashKeySegments(string $key): array
    {
        $segments = [];
        foreach (KeyValidator::segments($key) as $keyPiece) {
            $segments[] = (str_starts_with($keyPiece, '@') ? '@' : '').md5($keyPiece);
        }

        return $segments;
    }

    /**
     * 按 "/" 拆分键并对每段做哈希，生成 Redis 键名使用的分段列表.
     *
     * @param string|callable(string): string $hash
     *
     * @return array<int, string>
     *
     * @deprecated 仅为兼容保留；内部已改用 {@see hashKeySegments()}（复用
     *             {@see KeyValidator::segments()}），可见性将在下一个大版本
     *             收紧为 private
     */
    public static function normalizeKeys(string $key, string|callable $hash = 'md5')
    {
        $pKey = [];
        $hashFn = static fn (string $value): string => is_callable($hash) ? (string) $hash($value) : hash($hash, $value);
        foreach (KeyValidator::segments($key) as $keyPiece) {
            $prefix = str_starts_with($keyPiece, '@') ? '@' : '';
            $pKey[] = $prefix.$hashFn($keyPiece);
        }

        return $pKey;
    }

    private function isGroupKey(string $key): bool
    {
        return str_starts_with($key, self::GROUP_KEY_PREFIX);
    }

    /**
     * 载荷里是否含有 __PHP_Incomplete_Class（含嵌套在数组/对象属性里的）.
     *
     * allowed_classes=false 或白名单外的类在反序列化后变成
     * __PHP_Incomplete_Class：这种值对业务毫无意义，必须按未命中处理。
     */
    private static function containsIncompleteClass(mixed $value, int $depth = 0): bool
    {
        if ($value instanceof \__PHP_Incomplete_Class) {
            return true;
        }
        // 防御性上限：避免异常结构导致的无限递归
        if ($depth > 8) {
            return false;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                if (self::containsIncompleteClass($item, $depth + 1)) {
                    return true;
                }
            }

            return false;
        }
        if ($value instanceof \stdClass) {
            foreach (get_object_vars($value) as $item) {
                if (self::containsIncompleteClass($item, $depth + 1)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * 记录写入失败（未注入 logger 时静默跳过）.
     */
    private function logWriteFailure(string $key, string $reason): void
    {
        if ($this->logger) {
            $this->logger->warning('Redis cache write failed', [
                'key' => $key,
                'error' => $reason,
            ]);
        }
    }
}
