<?php

declare(strict_types=1);

namespace kuiper\cache\singleflight;

use Psr\SimpleCache\CacheInterface;

/**
 * 单飞缓存（防击穿）：热点 key 过期瞬间的并发回填只允许一个进程回源.
 *
 * 这是 PSR-16 之外的扩展组件（PSR-16 接口没有 getOrCreate）：
 *
 *   $cache = new SingleFlightCache($psr16Cache, $redis);
 *   $value = $cache->getOrCreate('hot/key', 60, fn () => loadFromDatabase());
 *
 * 流程（SETNX 占位 + 双检 + 等待重读）：
 * 1. get 命中直接返回；
 * 2. SETNX 抢占位锁（自带 TTL 防死锁——占位进程崩溃后锁自动过期）；
 * 3. 抢到锁：双检（可能占位期间别人已写好）→ 回源 → 写缓存 → 用 Lua
 *    比对 token 释放锁（只删自己的锁，不误删超时后被他人接管的新锁）；
 * 4. 没抢到：轮询重读缓存，等占位进程写好；等待超过 maxWaitSeconds
 *    时自己回源兜底（保证调用方拿到值，代价是多回源一次）。
 *
 * 降级：未提供 \Redis（ext-redis 未安装）时退化为 get→produce→set，
 * 语义正确只是没有跨进程单飞。
 *
 * 占位锁是全局的（Redis 原子 SETNX），所以单飞对多进程同样成立。
 */
class SingleFlightCache implements CacheInterface
{
    private const RELEASE_LOCK_LUA = <<<'LUA'
        if redis.call('get', KEYS[1]) == ARGV[1] then
            return redis.call('del', KEYS[1])
        else
            return 0
        end
        LUA;

    private const POLL_INTERVAL_MICROSECONDS = 20000;

    private CacheInterface $cache;

    private ?\Redis $redis;

    private string $lockPrefix;

    /** @var callable(string, string): void|null */
    private $logger;

    /**
     * @param CacheInterface                      $cache      数据缓存（多级链或任意 PSR-16 实现）
     * @param \Redis|null                         $redis      单飞锁用的 Redis 连接；null 时退化为
     *                                                        无单飞的 get→produce→set（ext-redis 未安装）
     * @param string                              $lockPrefix 占位锁键前缀；多应用共享 Redis 时按应用区分
     * @param callable(string, string): void|null $logger     可选日志（level, message）
     */
    public function __construct(CacheInterface $cache, ?\Redis $redis = null, string $lockPrefix = 'kuiper-cache:sf:', ?callable $logger = null)
    {
        $this->cache = $cache;
        $this->redis = $redis;
        $this->lockPrefix = $lockPrefix;
        $this->logger = $logger;
    }

    /**
     * 读取缓存、未命中时回源并单飞写入.
     *
     * @param string   $key            缓存键
     * @param callable $producer       回源函数：`() => mixed`，只在需要时调用
     * @param int|null $ttl            写缓存的 TTL（秒）；null 表示永久（跟随底层实现语义）
     * @param float    $maxWaitSeconds 等待占位进程写好的最长时间；超时后自己回源兜底
     *
     * @return mixed producer 的返回值或缓存中的值
     */
    public function getOrCreate(string $key, callable $producer, ?int $ttl = null, float $maxWaitSeconds = 5.0): mixed
    {
        // 哨兵对象区分「命中且值等于 default」与「miss」
        $miss = new \stdClass();
        $hit = $this->cache->get($key, $miss);
        if ($hit !== $miss) {
            return $hit;
        }

        if (null === $this->redis) {
            // 降级：无 Redis 时没有跨进程锁，语义正确（只 produce 一次），
            // 但并发进程可能各自回源
            return $this->produceAndStore($key, $producer, $ttl);
        }

        $lockKey = $this->lockPrefix.md5($key);
        $token = uniqid('sf-', true);
        // 占位锁 TTL 必须覆盖最长等待窗口：持锁进程崩溃后由 TTL 兜底释放
        $lockTtl = max(1, (int) ceil($maxWaitSeconds)) + 1;

        $acquired = false;
        try {
            $acquired = (bool) $this->redis->set($lockKey, $token, ['nx', 'ex' => $lockTtl]);
        } catch (\Throwable $e) {
            // Redis 抖动：与「没抢到锁」同等处理——等待持锁者写好，超时再自己
            // 回源兜底（文案必须与实际行为一致：此处并不是直接回源）
            $this->log('warning', sprintf('Single-flight lock acquisition failed, falling back to wait-then-produce: %s', $e->getMessage()));
        }

        if (!$acquired) {
            return $this->waitForOtherProducer($key, $miss, $producer, $ttl, $maxWaitSeconds);
        }

        try {
            // 双检：占锁期间其它进程可能已经写好（例如我们的锁是接管了过期的旧锁）
            $doubleCheck = $this->cache->get($key, $miss);
            if ($doubleCheck !== $miss) {
                return $doubleCheck;
            }

            return $this->produceAndStore($key, $producer, $ttl);
        } finally {
            $this->releaseLock($lockKey, $token);
        }
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->cache->get($key, $default);
    }

    public function set(string $key, mixed $value, int|\DateInterval|null $ttl = null): bool
    {
        return $this->cache->set($key, $value, $ttl);
    }

    public function delete(string $key): bool
    {
        return $this->cache->delete($key);
    }

    public function clear(): bool
    {
        return $this->cache->clear();
    }

    /**
     * @param iterable<string> $keys
     *
     * @return iterable<string, mixed>
     */
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        return $this->cache->getMultiple($keys, $default);
    }

    /**
     * @param iterable<string, mixed> $values
     */
    public function setMultiple(iterable $values, int|\DateInterval|null $ttl = null): bool
    {
        return $this->cache->setMultiple($values, $ttl);
    }

    /**
     * @param iterable<string> $keys
     */
    public function deleteMultiple(iterable $keys): bool
    {
        return $this->cache->deleteMultiple($keys);
    }

    public function has(string $key): bool
    {
        return $this->cache->has($key);
    }

    private function produceAndStore(string $key, callable $producer, ?int $ttl): mixed
    {
        $value = $producer();
        $this->cache->set($key, $value, $ttl);

        return $value;
    }

    /**
     * 等待持锁进程把值写好；超时兜底自己回源（保证调用方拿到值）.
     */
    private function waitForOtherProducer(string $key, \stdClass $miss, callable $producer, ?int $ttl, float $maxWaitSeconds): mixed
    {
        $deadline = microtime(true) + $maxWaitSeconds;
        do {
            usleep(self::POLL_INTERVAL_MICROSECONDS);
            $hit = $this->cache->get($key, $miss);
            if ($hit !== $miss) {
                return $hit;
            }
        } while (microtime(true) < $deadline);

        // 占位进程迟迟没写好（崩溃但锁还没过期 / 回源太慢）：
        // 自己回源保证正确性，宁可多回源一次也不把 null/超时暴露给调用方
        $this->log('warning', sprintf('Single-flight wait for key %s timed out after %.1fs, producing directly', $key, $maxWaitSeconds));

        return $this->produceAndStore($key, $producer, $ttl);
    }

    private function releaseLock(string $lockKey, string $token): void
    {
        if (null === $this->redis) {
            return;
        }
        try {
            // Lua 比对 token 再删：锁过期后可能已被他人接管，不能误删
            $this->redis->eval(self::RELEASE_LOCK_LUA, [$lockKey, $token], 1);
        } catch (\Throwable $e) {
            $this->log('warning', sprintf('Single-flight lock release failed (lock expires by TTL): %s', $e->getMessage()));
        }
    }

    private function log(string $level, string $message): void
    {
        if (null !== $this->logger) {
            ($this->logger)($level, $message);
        }
    }
}
