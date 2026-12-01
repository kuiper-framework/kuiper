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

namespace kuiper\resilience\circuitbreaker;

use kuiper\resilience\core\Clock;
use kuiper\resilience\core\SimpleClock;

/**
 * 基于 Redis 的状态存储，可在多个进程间共享熔断器状态.
 */
class RedisStateStore implements StateStore
{
    private const OPEN = 'open';

    private readonly \Redis $redis;

    private readonly Clock $clock;

    /**
     * RedisStateStore constructor.
     *
     * @param object     $redis     Redis 连接对象（需要 ext-redis 扩展）
     * @param string     $keyPrefix 存储键前缀
     * @param Clock|null $clock     时间源，OPEN 时间戳由它记录
     */
    public function __construct(object $redis, private readonly string $keyPrefix = 'circuitbreaker', ?Clock $clock = null)
    {
        if (!class_exists(\Redis::class)) {
            throw new \RuntimeException('RedisStateStore requires the ext-redis extension, please install phpredis first.');
        }
        if (!$redis instanceof \Redis) {
            throw new \InvalidArgumentException(sprintf('Argument 1 passed to %s must be a \Redis instance, got %s', __METHOD__, get_debug_type($redis)));
        }
        $this->redis = $redis;
        $this->clock = $clock ?? new SimpleClock();
    }

    /**
     * {@inheritDoc}
     */
    public function getState(string $name): State
    {
        $value = $this->toInt($this->redis->get($this->keyPrefix.$name));

        return State::tryFrom($value) ?? State::CLOSED;
    }

    /**
     * {@inheritDoc}
     */
    public function setState(string $name, State $state): void
    {
        $value = [
            $this->keyPrefix.$name => $state->value,
        ];
        if (State::OPEN === $state) {
            $value[$this->keyPrefix.self::OPEN.$name] = $this->clock->getTimeInMillis();
        }
        $this->redis->mSet($value);
    }

    /**
     * {@inheritDoc}
     */
    public function getOpenAt(string $name): int
    {
        $values = $this->redis->mGet([
            $this->keyPrefix.$name,
            $this->keyPrefix.self::OPEN.$name,
        ]);
        if (!is_array($values) || !isset($values[0], $values[1])) {
            return 0;
        }
        $state = $values[0];
        $openAt = $values[1];
        if (!is_numeric($state) || State::OPEN->value !== (int) $state) {
            return 0;
        }

        return is_numeric($openAt) ? (int) $openAt : 0;
    }

    /**
     * 将存储的原始值转换为整数，无法转换时返回 0.
     *
     * @param mixed $value 存储的原始值
     */
    private function toInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * {@inheritDoc}
     */
    public function getAttempts(string $name): int
    {
        $value = $this->toInt($this->redis->get($this->keyPrefix.'attempts'.$name));

        return $value;
    }

    /**
     * {@inheritDoc}
     */
    public function setAttempts(string $name, int $attempts): void
    {
        $this->redis->set($this->keyPrefix.'attempts'.$name, $attempts);
    }

    /**
     * {@inheritDoc}
     */
    public function clear(string $name): void
    {
        // 状态键、OPEN 时间戳键与 attempts 键一并清理
        $this->redis->del($this->keyPrefix.$name, $this->keyPrefix.self::OPEN.$name, $this->keyPrefix.'attempts'.$name);
    }
}
