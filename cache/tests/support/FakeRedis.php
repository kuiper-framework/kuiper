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
 * RedisDriver 只用到 get / setex / del / incr / scan 五个命令，这里用内存数组实现，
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
     * 置为 true 时 set() 返回 false，用于模拟 Redis 写失败.
     */
    public bool $failSet = false;

    /**
     * 置为 true 时 setex() 返回 false，用于模拟 Redis 写失败.
     */
    public bool $failSetex = false;

    /**
     * 置为 true 时 get() 抛异常，用于模拟 Redis 读失败.
     */
    public bool $failGet = false;

    /**
     * 调用记录：['method' => 'get', 'key' => ..., ...].
     *
     * @var array<int, array<string, mixed>>
     */
    public array $calls = [];

    public function get(string $key): mixed
    {
        $this->calls[] = ['method' => 'get', 'key' => $key];
        if ($this->failGet) {
            throw new \RedisException('connection lost');
        }

        return $this->store[$key] ?? false;
    }

    public function set(string $key, mixed $value, mixed $options = null): \Redis|string|bool
    {
        $this->calls[] = ['method' => 'set', 'key' => $key, 'value' => $value];
        if ($this->failSet) {
            return false;
        }
        $this->store[$key] = $value;

        return true;
    }

    public function setex(string $key, int $expire, mixed $value): mixed
    {
        $this->calls[] = ['method' => 'setex', 'key' => $key, 'ttl' => $expire, 'value' => $value];
        // 与真实 Redis 服务端行为一致：EX 必须是 (0, 2^31-1] 的整数，
        // 越界（如 PHP_INT_MAX 表示的永久条目）服务端报 invalid expire time，
        // ext-redis 以 RedisException 抛出
        if ($expire <= 0 || $expire > 2147483647) {
            throw new \RedisException("invalid expire time in 'setex' command");
        }
        if ($this->failSetex) {
            return false;
        }
        $this->store[$key] = $value;

        return true;
    }

    public function del(array|string $key, string ...$other_keys): \Redis|int|false
    {
        $keys = array_merge(is_array($key) ? $key : [$key], $other_keys);
        $this->calls[] = ['method' => 'del', 'key' => $key, 'keys' => $keys];
        $deleted = 0;
        foreach ($keys as $oneKey) {
            if (array_key_exists($oneKey, $this->store)) {
                unset($this->store[$oneKey]);
                ++$deleted;
            }
        }

        return $deleted;
    }

    public function incr(string $key, int $by = 1): \Redis|int|false
    {
        $this->calls[] = ['method' => 'incr', 'key' => $key, 'by' => $by];
        $current = (int) ($this->store[$key] ?? 0);
        $this->store[$key] = $current + $by;

        return $current + $by;
    }

    /**
     * 模拟 SCAN：支持形如 "前缀*" 的 MATCH 模式，一次返回全部命中键，
     * 游标置 0 表示迭代完成（与真实 SCAN 的循环语义兼容）.
     *
     * @param string|int|null $iterator
     */
    public function scan(&$iterator, $pattern = null, $count = 0, $type = null): array|false
    {
        $this->calls[] = ['method' => 'scan', 'pattern' => $pattern, 'count' => $count];
        $keys = [];
        foreach (array_keys($this->store) as $key) {
            if (null === $pattern || $this->matchGlob((string) $pattern, $key)) {
                $keys[] = $key;
            }
        }
        sort($keys);
        $iterator = 0;

        return $keys;
    }

    /**
     * 取出最后一次指定命令的调用记录.
     *
     * @return array<string, mixed>|null
     */
    public function lastCall(string $method): ?array
    {
        $matched = $this->callsOf($method);

        return [] === $matched ? null : $matched[count($matched) - 1];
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

    /**
     * 简化版 glob 匹配：支持 '*'（任意长度）、'?'（单字符）和 '[0-9a-f]' 字符类，
     * 与 Redis 的 MATCH 语义兼容（反斜杠转义）.
     */
    private function matchGlob(string $pattern, string $key): bool
    {
        $regex = '';
        $length = strlen($pattern);
        for ($i = 0; $i < $length; ++$i) {
            $char = $pattern[$i];
            if ('\\' === $char && $i + 1 < $length) {
                $regex .= preg_quote($pattern[++$i], '#');

                continue;
            }
            if ('*' === $char) {
                $regex .= '.*';

                continue;
            }
            if ('?' === $char) {
                $regex .= '.';

                continue;
            }
            if ('[' === $char) {
                $end = strpos($pattern, ']', $i);
                if (false !== $end) {
                    $class = substr($pattern, $i, $end - $i + 1);
                    $regex .= str_starts_with($class, '[^') ? $class : '['.substr($class, 1);
                    $i = $end;

                    continue;
                }
            }
            $regex .= preg_quote($char, '#');
        }

        return 1 === preg_match('/\A'.$regex.'\z/', $key);
    }
}
