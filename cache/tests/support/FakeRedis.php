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

namespace kuiper\cache\support;

/**
 * 不依赖真实 Redis 服务的 \Redis 替身.
 *
 * RedisDriver 只用到 get / setex / del / incr 四个命令，这里用内存数组实现，
 * 并记录每次调用的参数，便于断言「键映射」「TTL」「group 索引自增」等行为。
 */
final class FakeRedis extends \Redis
{
    /**
     * 模拟服务端存储：key => value.
     *
     * @var array<string, mixed>
     */
    public array $store = [];

    /**
     * 调用记录：['method' => 'get', 'key' => ..., ...].
     *
     * @var array<int, array<string, mixed>>
     */
    public array $calls = [];

    public function get(string $key): mixed
    {
        $this->calls[] = ['method' => 'get', 'key' => $key];

        return $this->store[$key] ?? false;
    }

    public function set(string $key, mixed $value, mixed $options = null): \Redis|string|bool
    {
        $this->calls[] = ['method' => 'set', 'key' => $key, 'value' => $value];
        $this->store[$key] = $value;

        return true;
    }

    public function setex(string $key, int $expire, mixed $value): mixed
    {
        $this->calls[] = ['method' => 'setex', 'key' => $key, 'ttl' => $expire, 'value' => $value];
        $this->store[$key] = $value;

        return true;
    }

    public function del(array|string $key, string ...$other_keys): \Redis|int|false
    {
        $this->calls[] = ['method' => 'del', 'key' => $key];
        unset($this->store[$key]);

        return 1;
    }

    public function incr(string $key, int $by = 1): \Redis|int|false
    {
        $this->calls[] = ['method' => 'incr', 'key' => $key, 'by' => $by];
        $current = (int) ($this->store[$key] ?? 0);
        $this->store[$key] = $current + $by;

        return $current + $by;
    }

    /**
     * 取出最后一次指定命令的调用记录.
     *
     * @return array<string, mixed>|null
     */
    public function lastCall(string $method): ?array
    {
        $matched = $this->callsOf($method);

        return $matched === [] ? null : $matched[count($matched) - 1];
    }

    /**
     * 取出全部指定命令的调用记录.
     *
     * @return array<int, array<string, mixed>>
     */
    public function callsOf(string $method): array
    {
        return array_values(array_filter($this->calls, static fn (array $call): bool => $call['method'] === $method));
    }

    /**
     * @return array<int, string>
     */
    public function storedKeys(): array
    {
        return array_keys($this->store);
    }
}
