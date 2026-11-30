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
 */
class RedisCounter implements Counter
{
    /**
     * Redis 客户端.
     */
    private readonly \Redis $redis;

    /**
     * @param \Redis $redis Redis 客户端实例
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

    public function increment(int $value = 1): int
    {
        $result = $this->redis->incrBy($this->key, $value);

        return \is_int($result) ? $result : 0;
    }

    public function get(): int
    {
        $value = $this->redis->get($this->key);

        return \is_string($value) ? (int) $value : 0;
    }

    public function set(int $value): void
    {
        $this->redis->set($this->key, $value);
    }

    public function decrement(int $value = 1): int
    {
        $result = $this->redis->decrBy($this->key, $value);

        return \is_int($result) ? $result : 0;
    }
}
