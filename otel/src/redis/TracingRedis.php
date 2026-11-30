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

namespace kuiper\otel\redis;

/**
 * 带埋点的 Redis 连接：继承 `\Redis`，对常用命令包一层 span + 指标。
 *
 * 之所以用子类而不是装饰器，是因为 kuiper 缓存驱动要求连接是 `\Redis`
 * 实例（`instanceof \Redis`），子类可以无侵入地替换。
 *
 * 通过 `RedisFactory` 的 `class` 选项创建（连接、鉴权逻辑全部复用
 * 父类工厂），创建后调用 {@see setTracer()} 注入埋点器；未注入时所有
 * 方法直通父类，零额外开销。
 */
final class TracingRedis extends \Redis
{
    private ?RedisTracer $tracer = null;

    public function setTracer(RedisTracer $tracer): void
    {
        $this->tracer = $tracer;
    }

    /**
     * 执行一条命令：有埋点器时包 span，否则直通.
     *
     * @template T
     *
     * @param callable(): T $execute
     *
     * @return T
     */
    private function traceCommand(string $command, callable $execute): mixed
    {
        if (null === $this->tracer) {
            return $execute();
        }

        return $this->tracer->trace($command, $execute);
    }

    public function get(string $key): mixed
    {
        return $this->traceCommand('GET', fn (): mixed => parent::get($key));
    }

    /**
     * @param array<int, string> $keys
     *
     * @return \Redis|false|array<string, mixed>
     */
    /**
     * @param array<int|string, mixed>|int|null $options
     */
    public function set(string $key, mixed $value, mixed $options = null): \Redis|string|bool
    {
        return $this->traceCommand('SET', fn (): \Redis|string|bool => parent::set($key, $value, $options));
    }

    /**
     * @return \Redis|bool
     */
    public function setex(string $key, int $expire, mixed $value)
    {
        return $this->traceCommand('SETEX', fn (): \Redis|bool => parent::setex($key, $expire, $value));
    }

    public function setnx(string $key, mixed $value): \Redis|bool
    {
        return $this->traceCommand('SETNX', fn (): \Redis|bool => parent::setnx($key, $value));
    }

    /**
     * @param array<int, string>|string $key
     */
    public function del(array|string $key, string ...$otherKeys): \Redis|int|false
    {
        return $this->traceCommand('DEL', fn (): \Redis|int|false => parent::del($key, ...$otherKeys));
    }

    public function incr(string $key, int $by = 1): \Redis|int|false
    {
        return $this->traceCommand('INCR', fn (): \Redis|int|false => parent::incr($key, $by));
    }

    public function incrBy(string $key, int $value): \Redis|int|false
    {
        return $this->traceCommand('INCRBY', fn (): \Redis|int|false => parent::incrBy($key, $value));
    }

    public function decr(string $key, int $by = 1): \Redis|int|false
    {
        return $this->traceCommand('DECR', fn (): \Redis|int|false => parent::decr($key, $by));
    }

    public function decrBy(string $key, int $value): \Redis|int|false
    {
        return $this->traceCommand('DECRBY', fn (): \Redis|int|false => parent::decrBy($key, $value));
    }

    public function expire(string $key, int $timeout, ?string $mode = null): \Redis|bool
    {
        return $this->traceCommand('EXPIRE', fn (): \Redis|bool => parent::expire($key, $timeout, $mode));
    }

    public function ttl(string $key): \Redis|int|false
    {
        return $this->traceCommand('TTL', fn (): \Redis|int|false => parent::ttl($key));
    }

    /**
     * @param array<int, string>|string $key
     * @param string                    ...$otherKeys
     */
    public function exists(mixed $key, mixed ...$otherKeys): \Redis|int|bool
    {
        return $this->traceCommand('EXISTS', fn (): \Redis|int|bool => parent::exists($key, ...$otherKeys));
    }

    public function ping(?string $message = null): \Redis|string|bool
    {
        return $this->traceCommand('PING', fn (): \Redis|string|bool => parent::ping($message));
    }

    public function hGet(string $key, string $member): mixed
    {
        return $this->traceCommand('HGET', fn (): mixed => parent::hGet($key, $member));
    }

    public function hSet(string $key, mixed ...$fieldsAndValues): \Redis|int|false
    {
        return $this->traceCommand('HSET', fn (): \Redis|int|false => parent::hSet($key, ...$fieldsAndValues));
    }

    public function hDel(string $key, string $field, string ...$otherFields): \Redis|int|false
    {
        return $this->traceCommand('HDEL', fn (): \Redis|int|false => parent::hDel($key, $field, ...$otherFields));
    }

    /**
     * @return \Redis|false|array<string>
     */
    public function hGetAll(string $key): \Redis|array|false
    {
        return $this->traceCommand('HGETALL', /** @return \Redis|false|array<string> */ fn (): \Redis|array|false => parent::hGetAll($key));
    }

    /**
     * @param array<int|string, string> $fields
     *
     * @return \Redis|false|array<string, mixed>
     */
    public function hMget(string $key, array $fields): \Redis|array|false
    {
        return $this->traceCommand('HMGET', /** @return \Redis|false|array<string, mixed> */ fn (): \Redis|array|false => parent::hMget($key, $fields));
    }

    /**
     * @param array<string, mixed> $fieldvals
     */
    public function hMset(string $key, array $fieldvals): \Redis|bool
    {
        return $this->traceCommand('HMSET', fn (): \Redis|bool => parent::hMset($key, $fieldvals));
    }

    public function lPush(string $key, mixed ...$elements): \Redis|int|false
    {
        return $this->traceCommand('LPUSH', fn (): \Redis|int|false => parent::lPush($key, ...$elements));
    }

    public function rPush(string $key, mixed ...$elements): \Redis|int|false
    {
        return $this->traceCommand('RPUSH', fn (): \Redis|int|false => parent::rPush($key, ...$elements));
    }

    /**
     * @return \Redis|false|array<mixed>
     */
    public function lrange(string $key, int $start, int $end): \Redis|array|false
    {
        return $this->traceCommand('LRANGE', /** @return \Redis|false|array<mixed> */ fn (): \Redis|array|false => parent::lrange($key, $start, $end));
    }

    /**
     * @param string ...$otherValues
     */
    public function sAdd(string $key, mixed $value, mixed ...$otherValues): \Redis|int|false
    {
        return $this->traceCommand('SADD', fn (): \Redis|int|false => parent::sAdd($key, $value, ...$otherValues));
    }

    /**
     * @return \Redis|false|list<string>
     */
    public function sMembers(string $key): \Redis|array|false
    {
        return $this->traceCommand('SMEMBERS', /** @return \Redis|false|list<string> */ fn (): \Redis|array|false => parent::sMembers($key));
    }

    /**
     * @param string ...$otherValues
     */
    public function srem(string $key, mixed $value, mixed ...$otherValues): \Redis|int|false
    {
        return $this->traceCommand('SREM', fn (): \Redis|int|false => parent::srem($key, $value, ...$otherValues));
    }

    /**
     * @param array<int|string, mixed>|float $scoreOrOptions
     */
    public function zAdd(string $key, array|float $scoreOrOptions, mixed ...$moreScoresAndMems): \Redis|int|float|false
    {
        return $this->traceCommand('ZADD', fn (): \Redis|int|float|false => parent::zAdd($key, $scoreOrOptions, ...$moreScoresAndMems));
    }

    /**
     * @param array<int|string, mixed>|bool|null $options
     *
     * @return \Redis|false|array<mixed>
     */
    public function zRange(string $key, string|int $start, string|int $end, array|bool|null $options = null): \Redis|array|false
    {
        return $this->traceCommand('ZRANGE', /** @return \Redis|false|array<mixed> */ fn (): \Redis|array|false => parent::zRange($key, $start, $end, $options));
    }

    public function select(int $db): \Redis|bool
    {
        return $this->traceCommand('SELECT', fn (): \Redis|bool => parent::select($db));
    }
}
