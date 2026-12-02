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
 * 单飞占位锁用的 \Redis 替身.
 *
 * 需要 ext-redis 的真实语义才能测出单飞的行为：
 * - `SET key value NX EX ttl`：仅当键不存在（或已过期）时写入，否则返回 false；
 * - 键过期后可以重新抢占——模拟「持锁进程崩溃后锁自动过期」；
 * - `EVAL` 释放锁脚本：只有 token 一致才删除锁。
 *
 * 时间用可控的虚拟时钟推进（{@see advance()}），测试不必真的等待 TTL。
 */
final class SingleFlightFakeRedis extends \Redis
{
    /**
     * @var array<string, array{value: string, expiresAt: int|null}>
     */
    public array $store = [];

    /**
     * @var array<int, array<string, mixed>>
     */
    public array $calls = [];

    /**
     * 虚拟时钟（秒）.
     */
    public int $now = 1000000;

    /**
     * 置为 true 时 set() 抛异常，模拟 Redis 抖动.
     */
    public bool $failSet = false;

    public function set(string $key, mixed $value, mixed $options = null): \Redis|string|bool
    {
        $options = $this->normalizeOptions($options);
        $this->calls[] = [
            'method' => 'set',
            'key' => $key,
            'value' => $value,
            'options' => $options,
        ];
        if ($this->failSet) {
            throw new \RedisException('connection lost');
        }
        if ($options['nx'] && $this->hasKey($key)) {
            return false;
        }
        $ex = $options['ex'];
        $this->store[$key] = [
            'value' => (string) $value,
            'expiresAt' => null !== $ex ? $this->now + (int) $ex : null,
        ];

        return true;
    }

    /**
     * ext-redis 的选项既支持 ['nx', 'ex' => 10] 也支持 ['NX', 'EX' => 10]，
     * 这里统一成 ['nx' => bool, 'ex' => int|null].
     *
     * @return array{nx: bool, ex: int|null}
     */
    private function normalizeOptions(mixed $options): array
    {
        $normalized = ['nx' => false, 'ex' => null];
        if (!is_array($options)) {
            return $normalized;
        }
        foreach ($options as $key => $value) {
            if (is_int($key)) {
                // 列表写法：['nx', 'ex']
                $name = strtolower((string) $value);
                if ('ex' === $name) {
                    continue;
                }
                $normalized['nx'] = true;

                continue;
            }
            $name = strtolower((string) $key);
            if ('nx' === $name) {
                $normalized['nx'] = true;
            } elseif ('ex' === $name) {
                $normalized['ex'] = (int) $value;
            }
        }

        return $normalized;
    }

    public function get(string $key): mixed
    {
        $this->calls[] = ['method' => 'get', 'key' => $key];
        if (!$this->hasKey($key)) {
            return false;
        }

        return $this->store[$key]['value'];
    }

    public function del(array|string $key, string ...$other_keys): \Redis|int|false
    {
        $keys = array_merge(is_array($key) ? $key : [$key], $other_keys);
        $this->calls[] = ['method' => 'del', 'key' => $key, 'keys' => $keys];
        $deleted = 0;
        foreach ($keys as $oneKey) {
            if ($this->hasKey($oneKey)) {
                unset($this->store[$oneKey]);
                ++$deleted;
            }
        }

        return $deleted;
    }

    /**
     * 只实现单飞用的「释放锁」脚本：token 比对一致才删除.
     */
    public function eval(string $script, array $args = [], int $num_keys = 0): mixed
    {
        $this->calls[] = [
            'method' => 'eval',
            'script' => $script,
            'args' => $args,
        ];
        $key = $args[0] ?? null;
        $token = $args[1] ?? null;
        if (!\is_string($key) || !\is_string($token)) {
            return false;
        }
        if (!$this->hasKey($key)) {
            return 0;
        }
        if ($this->store[$key]['value'] !== $token) {
            return 0;
        }
        unset($this->store[$key]);

        return 1;
    }

    /**
     * 推进虚拟时钟（秒）.
     */
    public function advance(int $seconds): void
    {
        $this->now += $seconds;
    }

    /**
     * 键是否存在（过期即视为不存在）.
     */
    public function hasKey(string $key): bool
    {
        if (!isset($this->store[$key])) {
            return false;
        }
        $expiresAt = $this->store[$key]['expiresAt'];
        if (null !== $expiresAt && $expiresAt <= $this->now) {
            unset($this->store[$key]);

            return false;
        }

        return true;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function callsOf(string $method): array
    {
        return array_values(array_filter(
            $this->calls,
            static fn (array $call): bool => $call['method'] === $method
        ));
    }
}
