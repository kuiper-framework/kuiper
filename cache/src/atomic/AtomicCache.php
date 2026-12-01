<?php

declare(strict_types=1);

namespace kuiper\cache\atomic;

use kuiper\cache\stash\KeyValidator;

/**
 * 原子缓存操作（基于 Redis Lua / 原生命令，非 PHP 层 check-then-set）.
 *
 * 这是 PSR-16 之外的扩展接口：PSR-16 的接口集没有 compare-and-set、
 * 原子递增等原语，多进程「读-改-写」会丢更新（实测 8 进程 × 50 次丢
 * 约 76-79%）。需要跨进程原子性时用本组件。
 *
 * **键空间说明**：本组件的键与 PSR-16 缓存的键空间**互相独立**——
 * PSR-16 的值经过驱动序列化包装（如 serialize(['data'=>..])），原子操作
 * 必须直接操作原生标量/序列化值才能在 Redis 侧保持原子。请把计数器、
 * 分布式协调标记等存在本组件的键空间里，与缓存条目分开。
 *
 * 原子性来源：
 * - increment：原生 INCRBY / HINCRBY 级原子命令（EXPIRE 用 NX 语义在
 *   同一 Lua 脚本内完成，避免「递增成功但首次过期设置失败」的窗口）；
 * - compareAndSet：Lua 脚本内 GET + 比较 + SET 一次完成，
 *   预期值按 serialize 后的字节串比对（支持任意可序列化值）。
 */
class AtomicCache
{
    private const CAS_LUA = <<<'LUA'
        -- 键不存在时 redis.call('get') 返回 nil，与哨兵串比对前先归一化
        local current = redis.call('get', KEYS[1]) or '__KUIPER_MISSING__'
        if current == ARGV[1] then
            redis.call('set', KEYS[1], ARGV[2])
            if ARGV[3] ~= '' then
                redis.call('expire', KEYS[1], tonumber(ARGV[3]))
            end
            return 1
        end
        return 0
        LUA;

    private const INCREMENT_LUA = <<<'LUA'
        local value = redis.call('incrby', KEYS[1], ARGV[1])
        if value == tonumber(ARGV[1]) and ARGV[2] ~= '' then
            redis.call('expire', KEYS[1], tonumber(ARGV[2]))
        end
        return value
        LUA;

    private \Redis $redis;

    private string $prefix;

    /**
     * @param \Redis $redis  Redis 连接（独立于 PSR-16 驱动的连接也可）
     * @param string $prefix 本组件键空间前缀；与 PSR-16 的 namespace 前缀
     *                       区分开，避免两侧互相覆盖
     */
    public function __construct(\Redis $redis, string $prefix = 'kuiper-cache:atomic:')
    {
        $this->redis = $redis;
        $this->prefix = $prefix;
    }

    /**
     * 原子递增计数器（跨进程无丢失）.
     *
     * @param string   $key 计数器键（原生 int 存储，不经 PSR-16 序列化）
     * @param int      $by  递增量（负数即递减）
     * @param int|null $ttl 首次创建该计数器时设置的过期秒数；已存在的计数器
     *                      不刷新 TTL（保持「计数到时间窗截止」的语义）
     *
     * @return int 递增后的新值
     */
    public function increment(string $key, int $by = 1, ?int $ttl = null): int
    {
        $this->assertKey($key);

        /** @var int|false $value */
        $value = $this->redis->eval(
            self::INCREMENT_LUA,
            [$this->realKey($key), (string) $by, null !== $ttl ? (string) $ttl : ''],
            1
        );
        if (false === $value) {
            throw new \RuntimeException(sprintf('Atomic increment failed for key %s', $key));
        }

        return (int) $value;
    }

    /**
     * 读取计数器当前值（未创建过返回 $default）.
     */
    public function getCounter(string $key, int $default = 0): int
    {
        $this->assertKey($key);
        $value = $this->redis->get($this->realKey($key));
        if (!is_string($value) || 1 !== preg_match('/\A-?\d+\z/', $value)) {
            return $default;
        }

        return (int) $value;
    }

    /**
     * 原子 compare-and-set：当前值等于 $expected 时写入 $newValue.
     *
     * 比较与写入在同一个 Lua 脚本内完成，多进程并发时不存在交错窗口。
     * 值按 serialize 后的字节串比对：读和写都必须走本组件（与 PSR-16
     * 缓存的序列化包装无关）.
     *
     * @param mixed    $expected 预期旧值；**null 表示「键必须不存在」**
     *                           （键存在而传 null 一定返回 false，无锁累加的
     *                           首次写入就用这个语义：get 未命中得到 null，
     *                           CAS(null, 1) 写入初始值）
     * @param mixed    $newValue 新值
     * @param int|null $ttl      写入后的过期秒数；null 表示保持永久
     *
     * @return bool true = 写入成功；false = 当前值不等于预期（竞态，调用方重读重试）
     */
    public function compareAndSet(string $key, mixed $expected, mixed $newValue, ?int $ttl = null): bool
    {
        $this->assertKey($key);
        $current = $this->redis->get($this->realKey($key));
        if (false === $current) {
            // 键不存在：只有预期「不存在」（expected === null）才匹配
            if (null !== $expected) {
                return false;
            }
            // 哨兵串与任何 serialize 输出（'s:N:"...";' 格式）都不可能相同
            $expectedSerialized = '__KUIPER_MISSING__';
        } else {
            if (!is_string($current) || null === $expected) {
                return false;
            }
            $unserialized = @unserialize($current, ['allowed_classes' => false]);
            if (false === $unserialized && 'b:0;' !== $current) {
                // 损坏数据不参与 CAS，返回 false 让调用方走重读路径
                return false;
            }
            if ($unserialized !== $expected) {
                return false;
            }
            // 直接比对 Redis 侧字节串，绕开二次序列化的歧义
            $expectedSerialized = $current;
        }

        /** @var int|false $result */
        $result = $this->redis->eval(
            self::CAS_LUA,
            [
                $this->realKey($key),
                $expectedSerialized,
                serialize($newValue),
                null !== $ttl ? (string) $ttl : '',
            ],
            1
        );
        if (false === $result) {
            throw new \RuntimeException(sprintf('Atomic compareAndSet failed for key %s', $key));
        }

        return 1 === (int) $result;
    }

    /**
     * 读取本组件键空间的值（未经 PSR-16 包装）.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $this->assertKey($key);
        $value = $this->redis->get($this->realKey($key));
        if (!is_string($value)) {
            return $default;
        }

        // @ 抑制：损坏数据由 unserialize 返回 false 识别（不会抛异常）
        $unserialized = @unserialize($value, ['allowed_classes' => false]);

        return false === $unserialized && 'b:0;' !== $value ? $default : $unserialized;
    }

    private function realKey(string $key): string
    {
        return $this->prefix.md5($key);
    }

    private function assertKey(string $key): void
    {
        KeyValidator::assertValid($key);
    }
}
