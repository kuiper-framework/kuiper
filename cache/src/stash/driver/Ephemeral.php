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

namespace kuiper\cache\stash\driver;

class Ephemeral extends AbstractDriver
{
    /**
     * @var array<string, array{data: mixed, expiration: int}>
     */
    private array $store = [];

    private int $maxItems = 256;

    /**
     * @var callable
     */
    private $timeFactory;

    private bool $serialized = true;

    /**
     * @var bool|string[] 允许反序列化的类，默认 true 与 symfony/cache 策略一致
     */
    private bool|array $allowedClasses = true;

    /**
     * 条目最大生存期（秒），0 表示不截断；仅用于 L1 层比池 TTL 更早失效的场景.
     */
    private int $maxLifetimeSeconds = 0;

    private float $fillRate = 0.6;

    /**
     * @param array<mixed> $options
     */
    protected function setOptions(array $options = []): void
    {
        if (isset($options['maxItems'])) {
            $maxItems = $options['maxItems'];
            $this->maxItems = is_numeric($maxItems) ? (int) $maxItems : $this->maxItems;
        }
        if (isset($options['serialized'])) {
            $this->serialized = (bool) $options['serialized'];
        } elseif (isset($options['serialize'])) {
            // CacheConfiguration 使用 serialize 作为配置键名
            $this->serialized = (bool) $options['serialize'];
        }
        $allowedClasses = $options['allowed_classes'] ?? $options['allowedClasses'] ?? true;
        if (is_array($allowedClasses)) {
            // list 写法取值（类名列表）；map 写法 ['Foo' => true] 取键名。
            // 原实现对 map 写法做 array_values + array_filter('is_string')，
            // 得到的是空数组（值是 bool 不是 string），unserialize 随之禁止一切类
            $this->allowedClasses = array_is_list($allowedClasses)
                ? array_values(array_filter($allowedClasses, 'is_string'))
                : array_keys($allowedClasses);
        } else {
            $this->allowedClasses = true === $allowedClasses;
        }
        if (isset($options['fillRate'])) {
            $fillRate = $options['fillRate'];
            $this->fillRate = is_scalar($fillRate) ? (float) $fillRate : $this->fillRate;
        }
        if (isset($options['maxLifetime'])) {
            $maxLifetime = $options['maxLifetime'];
            $this->maxLifetimeSeconds = is_scalar($maxLifetime) ? (int) $maxLifetime : $this->maxLifetimeSeconds;
        }
        if (isset($options['timeFactory'])) {
            $timeFactory = $options['timeFactory'];
            if (is_callable($timeFactory)) {
                $this->timeFactory = $timeFactory;
            } else {
                $this->timeFactory = 'time';
            }
        } else {
            $this->timeFactory = 'time';
        }
    }

    public function getData(string $key): array
    {
        $this->assertValidKey($key);
        if (!isset($this->store[$key])) {
            return [];
        }
        $data = $this->store[$key];
        if ($this->serialized && isset($data['data']) && is_string($data['data'])) {
            // unserialize 对损坏数据返回 false 并抛 warning（不抛异常），
            // 对象 __wakeup 抛出的异常则是 \Throwable：两者都要按 miss 处理
            try {
                $unserialized = @unserialize($data['data'], ['allowed_classes' => $this->allowedClasses]);
            } catch (\Throwable $e) {
                unset($this->store[$key]);

                return [];
            }
            // 'b:0;' 是合法的 serialize(false)，不能误判为损坏
            if (false === $unserialized && 'b:0;' !== $data['data']) {
                // 损坏条目清除，避免反复解析失败
                unset($this->store[$key]);

                return [];
            }
            $data['data'] = $unserialized;
        }
        $now = $this->currentTime();
        if (isset($data['expiration']) && $data['expiration'] > $now) {
            return $data;
        }

        return [];
    }

    public function storeData(string $key, mixed $data, int $expiration): bool
    {
        $this->assertValidKey($key);
        if ($this->maxItems > 0 && count($this->store) >= $this->maxItems) {
            $this->purge();
        }
        if ($this->serialized) {
            $data = serialize($data);
        }
        if ($this->maxLifetimeSeconds > 0) {
            $expiration = min($expiration, $this->currentTime() + $this->maxLifetimeSeconds);
        }

        $this->store[$key] = ['data' => $data, 'expiration' => $expiration];

        return true;
    }

    public function delete(string $key): bool
    {
        $this->assertValidKey($key);
        unset($this->store[$key]);

        return true;
    }

    public function clear(?string $key = null): bool
    {
        if (!isset($key)) {
            $this->store = [];
        } else {
            $this->assertValidKey($key);
            foreach ($this->store as $k => $v) {
                // 键树语义：仅删除 key 本身及其 '/'-分隔的子键，
                // 不能用裸前缀匹配（否则 clear('a') 会误删 'ab'/'ac'）
                if ($k === $key || str_starts_with($k, $key.'/')) {
                    unset($this->store[$k]);
                }
            }
        }

        return true;
    }

    private function currentTime(): int
    {
        return call_user_func($this->timeFactory);
    }

    public function purge(): bool
    {
        $count = count($this->store);
        $now = $this->currentTime();
        foreach ($this->store as $itemKey => $item) {
            if ($item['expiration'] <= $now) {
                unset($this->store[$itemKey]);
                --$count;
            }
        }

        if ($count > $this->maxItems) {
            // preserve_keys 必须为 true：数字字符串键（如 "123"）在 PHP 数组中是 int 键，
            // array_slice 默认会重排为 0..N，导致原有条目按原键读取时丢失
            $this->store = array_slice($this->store, -1 * (int) ($this->maxItems * $this->fillRate), null, true);
        }

        return true;
    }
}
