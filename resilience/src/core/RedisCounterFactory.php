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
 * 基于 Redis 的计数器工厂.
 *
 * 需要 redis 扩展，未安装时构造会抛出 {@see \RuntimeException}。
 */
class RedisCounterFactory extends AbstractCounterFactory
{
    /**
     * Redis 客户端.
     */
    private readonly \Redis $redis;

    /**
     * @param object $redis Redis 客户端实例（声明为 object 是为了在
     *                      ext-redis 未安装时给出友好的 RuntimeException，
     *                      运行时校验为 \Redis）
     */
    public function __construct(object $redis)
    {
        if (!class_exists(\Redis::class)) {
            throw new \RuntimeException('Redis extension is required to use '.self::class);
        }
        if (!$redis instanceof \Redis) {
            throw new \InvalidArgumentException('redis must be an instance of '.\Redis::class);
        }
        $this->redis = $redis;
    }

    protected function createInternal(string $name): Counter
    {
        return new RedisCounter($this->redis, $name);
    }
}
