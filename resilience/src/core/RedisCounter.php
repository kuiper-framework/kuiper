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

namespace kuiper\resilience\core;

/**
 * 基于 Redis 的计数器（多实例共享计数）.
 *
 * 需要 redis 扩展，未安装时构造会抛出 {@see \RuntimeException}。
 *
 * phpredis 的 getLastError() 是连接级残留状态：一次失败（如 WRONGTYPE）后，
 * 即使后续命令成功，该错误也会一直留在连接上。因此每条命令执行前都要先
 * clearLastError()，否则「键不存在」等正常返回会被残留错误误判为失败。
 */
class RedisCounter implements Counter
{
    /**
     * 原子消费配额的 Lua 脚本：当前值足够时减去 $n 并返回 1，否则返回 0.
     */
    private const TRY_CONSUME_SCRIPT = <<<'LUA'
local current = tonumber(redis.call('GET', KEYS[1]) or '0')
if current >= tonumber(ARGV[1]) then
    redis.call('DECRBY', KEYS[1], ARGV[1])
    return 1
end
return 0
LUA;

    /**
     * Redis 客户端.
     */
    private readonly \Redis $redis;

    /**
     * @param object $redis Redis 客户端实例（声明为 object 是为了在
     *                      ext-redis 未安装时给出友好的 RuntimeException，
     *                      运行时校验为 \Redis）
     * @param string $key   计数器在 Redis 中的键
     */
    public function __construct(object $redis, private readonly string $key)
    {
        if (!class_exists(\Redis::class)) {
            throw new \RuntimeException('Redis extension is required to use '.self::class);
        }
        if (!$redis instanceof \Redis) {
            throw new \InvalidArgumentException('redis must be an instance of '.\Redis::class);
        }
        $this->redis = $redis;
    }

    /**
     * {@inheritDoc}
     *
     * @throws RedisBackendException Redis 自增失败时（如键类型不匹配）抛出，
     *                               不再把失败静默映射为 0
     */
    public function increment(int $value = 1): int
    {
        $this->clearLastError();
        $result = $this->redis->incrBy($this->key, $value);
        if (!\is_int($result)) {
            throw new RedisBackendException(sprintf('Redis counter "%s" increment failed: %s', $this->key, $this->redis->getLastError() ?: 'unknown error'));
        }

        return $result;
    }

    /**
     * {@inheritDoc}
     *
     * 键不存在时返回 0；读取失败或存的不是数字时抛出 {@see RedisBackendException}，
     * 避免把错误伪装成合法的 0 计数。
     *
     * @throws RedisBackendException Redis 读取失败或值不是数字时抛出
     */
    public function get(): int
    {
        $this->clearLastError();
        $value = $this->redis->get($this->key);
        if (false === $value) {
            $error = $this->redis->getLastError();
            if (null !== $error) {
                throw new RedisBackendException(sprintf('Redis counter "%s" read failed: %s', $this->key, $error));
            }

            // 键不存在，视为 0
            return 0;
        }
        if (!is_numeric($value)) {
            throw new RedisBackendException(sprintf('Redis counter "%s" contains non-numeric value: %s', $this->key, get_debug_type($value)));
        }

        return (int) $value;
    }

    public function set(int $value): void
    {
        $this->clearLastError();
        if (!$this->redis->set($this->key, $value)) {
            throw new RedisBackendException(sprintf('Redis counter "%s" set failed: %s', $this->key, $this->redis->getLastError() ?: 'unknown error'));
        }
    }

    public function tryConsume(int $n = 1): bool
    {
        // 判断与递减必须在 Redis 端原子完成（Lua 脚本），否则协程切换会让
        // 配额被多扣成负数
        $this->clearLastError();
        $result = $this->redis->eval(
            self::TRY_CONSUME_SCRIPT,
            [$this->key, $n],
            1
        );
        if (!\is_int($result)) {
            throw new RedisBackendException(sprintf('Redis counter "%s" tryConsume failed: %s', $this->key, $this->redis->getLastError() ?: 'unknown error'));
        }

        return 1 === $result;
    }

    /**
     * {@inheritDoc}
     *
     * @throws RedisBackendException Redis 自减失败时（如键类型不匹配）抛出
     */
    public function decrement(int $value = 1): int
    {
        $this->clearLastError();
        $result = $this->redis->decrBy($this->key, $value);
        if (!\is_int($result)) {
            throw new RedisBackendException(sprintf('Redis counter "%s" decrement failed: %s', $this->key, $this->redis->getLastError() ?: 'unknown error'));
        }

        return $result;
    }

    /**
     * 清除连接上残留的上一条命令错误，避免 getLastError() 误报本次命令状态.
     */
    private function clearLastError(): void
    {
        $this->redis->clearLastError();
    }
}
