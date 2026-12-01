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
use kuiper\resilience\core\RedisBackendException;
use kuiper\resilience\core\SimpleClock;

/**
 * 基于 Redis 的状态存储，可在多个进程间共享熔断器状态.
 *
 * 失败策略是 fail-fast：键不存在时视为 CLOSED（正常初始化），但 Redis
 * 读取失败（如 WRONGTYPE）或存储的值损坏时抛出 {@see RedisBackendException}，
 * 不把错误静默当成"未熔断"——那会让熔断状态被悄悄重置且无任何痕迹。
 * 需要降级的调用方应捕获该异常并自行决定兜底行为。
 *
 * phpredis 的 getLastError() 是连接级残留状态：一次失败（如 WRONGTYPE）后，
 * 即使后续命令成功，该错误也会一直留在连接上。因此每条命令执行前都要先
 * clearLastError()，否则「键不存在」等正常返回会被残留错误误判为失败。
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
        $this->clearLastError();
        $value = $this->redis->get($this->keyPrefix.$name);
        if (false === $value) {
            $error = $this->redis->getLastError();
            if (null !== $error) {
                throw new RedisBackendException(sprintf('RedisStateStore failed to read state for "%s": %s', $name, $error));
            }

            // 键不存在：该熔断器从未进入过非默认状态
            return State::CLOSED;
        }
        if (!is_numeric($value)) {
            throw new RedisBackendException(sprintf('Corrupted state value for "%s": %s', $name, get_debug_type($value)));
        }
        $state = State::tryFrom((int) $value);
        if (null === $state) {
            throw new RedisBackendException(sprintf('Unknown state value %s for "%s"', $value, $name));
        }

        return $state;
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
        $this->clearLastError();
        if (!$this->redis->mSet($value)) {
            throw new RedisBackendException(sprintf('RedisStateStore failed to write state for "%s": %s', $name, $this->redis->getLastError() ?: 'unknown error'));
        }
    }

    /**
     * {@inheritDoc}
     */
    public function getOpenAt(string $name): int
    {
        $this->clearLastError();
        $values = $this->redis->mGet([
            $this->keyPrefix.$name,
            $this->keyPrefix.self::OPEN.$name,
        ]);
        if (false === $values) {
            $error = $this->redis->getLastError();

            throw new RedisBackendException(sprintf('RedisStateStore failed to read open time for "%s": %s', $name, $error ?? 'unknown error'));
        }
        $state = $values[0] ?? null;
        $openAt = $values[1] ?? null;
        if (!is_numeric($state) || State::OPEN->value !== (int) $state) {
            // 状态键不存在或不是 OPEN
            return 0;
        }

        return is_numeric($openAt) ? (int) $openAt : 0;
    }

    /**
     * {@inheritDoc}
     *
     * 与 getState 一样采用 fail-fast：Redis 读取失败或存储值损坏时抛出
     * {@see RedisBackendException}，不再静默归 0——后者会让递增退避悄悄失效。
     * 键不存在是正常情况（尚未记录失败），返回 0。
     */
    public function getAttempts(string $name): int
    {
        $this->clearLastError();
        $value = $this->redis->get($this->keyPrefix.'attempts'.$name);
        if (false === $value) {
            $error = $this->redis->getLastError();
            if (null !== $error) {
                throw new RedisBackendException(sprintf('RedisStateStore failed to read attempts for "%s": %s', $name, $error));
            }

            // 键不存在：尚未记录过失败
            return 0;
        }
        if (!is_numeric($value)) {
            throw new RedisBackendException(sprintf('Corrupted attempts value for "%s": %s', $name, get_debug_type($value)));
        }

        return (int) $value;
    }

    /**
     * {@inheritDoc}
     */
    public function setAttempts(string $name, int $attempts): void
    {
        $this->clearLastError();
        if (!$this->redis->set($this->keyPrefix.'attempts'.$name, $attempts)) {
            throw new RedisBackendException(sprintf('RedisStateStore failed to write attempts for "%s": %s', $name, $this->redis->getLastError() ?: 'unknown error'));
        }
    }

    /**
     * {@inheritDoc}
     */
    public function clear(string $name): void
    {
        // 状态键、OPEN 时间戳键与 attempts 键一并清理
        $this->clearLastError();
        $this->redis->del($this->keyPrefix.$name, $this->keyPrefix.self::OPEN.$name, $this->keyPrefix.'attempts'.$name);
    }

    /**
     * 清除连接上残留的上一条命令错误，避免 getLastError() 误报本次命令状态.
     */
    private function clearLastError(): void
    {
        $this->redis->clearLastError();
    }
}
