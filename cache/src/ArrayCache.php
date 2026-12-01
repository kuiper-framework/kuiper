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

namespace kuiper\cache;

use kuiper\cache\invalidation\LocalInvalidationInterface;
use kuiper\cache\stash\KeyValidator;
use Psr\SimpleCache\CacheInterface;

/**
 * An in-memory cache storage which implements PSR-16.
 */
class ArrayCache implements CacheInterface, LocalInvalidationInterface
{
    public const KEY_DATA = 0;
    public const KEY_EXPIRE = 1;

    /**
     * @var array<string, array{0: mixed, 1: int}>
     */
    private array $values = [];

    /**
     * @var callable|string
     */
    private readonly mixed $timeFactory;

    public function __construct(
        private readonly int $ttl = 60,
        private readonly int $capacity = 256,
        private readonly float $fillRate = 0.6,
        callable|string $timeFactory = 'time',
    ) {
        $this->timeFactory = $timeFactory;
    }

    private function currentTime(): int
    {
        $factory = $this->timeFactory;
        if (!is_callable($factory)) {
            return time();
        }
        $now = $factory();

        return is_int($now) ? $now : time();
    }

    protected function purge(): void
    {
        $count = count($this->values);
        $now = $this->currentTime();
        foreach ($this->values as $itemKey => $item) {
            if ($now > $item[self::KEY_EXPIRE]) {
                unset($this->values[$itemKey]);
                --$count;
            }
        }

        if ($count > $this->capacity) {
            // preserve_keys 必须为 true：数字字符串键（如 "123"）在 PHP 数组中是 int 键，
            // array_slice 默认会重排为 0..N，造成键映射错乱与跨键数据泄漏
            $this->values = array_slice($this->values, -1 * (int) ($this->capacity * $this->fillRate), null, true);
        }
    }

    /**
     * {@inheritdoc}
     */
    public function get($key, $default = null): mixed
    {
        $key = KeyValidator::normalize($key);
        if (!array_key_exists($key, $this->values)) {
            return $default;
        }
        $result = $this->values[$key];
        if ($this->currentTime() < $result[self::KEY_EXPIRE]) {
            return $result[self::KEY_DATA];
        }

        return $default;
    }

    /**
     * {@inheritdoc}
     */
    public function set($key, $value, $ttl = null): bool
    {
        $key = KeyValidator::normalize($key);
        $this->values[$key] = [
            self::KEY_DATA => $value,
            self::KEY_EXPIRE => $this->currentTime() + $this->ttlSeconds($ttl),
        ];
        if (count($this->values) > $this->capacity) {
            $this->purge();
        }

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function delete($key): bool
    {
        unset($this->values[KeyValidator::normalize($key)]);

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function clear(): bool
    {
        $this->values = [];

        return true;
    }

    /**
     * 失效本地条目（跨进程失效广播的本地侧）：进程内缓存本身就是本地层，
     * 与 delete() 等价，不会触碰任何共享层.
     */
    public function invalidateLocal(string $key): void
    {
        $this->delete($key);
    }

    /**
     * 清空本地条目（跨进程失效广播的本地侧）：与 clear() 等价.
     */
    public function clearLocal(): void
    {
        $this->clear();
    }

    /**
     * {@inheritdoc}
     */
    public function getMultiple($keys, $default = null): iterable
    {
        $keys = KeyValidator::normalizeKeys($keys);

        $now = $this->currentTime();
        $values = [];

        foreach ($keys as $key) {
            if (!array_key_exists($key, $this->values)) {
                $values[$key] = $default;
                continue;
            }

            $result = $this->values[$key];
            if ($now < $result[self::KEY_EXPIRE]) {
                $values[$key] = $result[self::KEY_DATA];
            } else {
                $values[$key] = $default;
            }
        }

        return $values;
    }

    /**
     * {@inheritdoc}
     *
     * @param iterable<string, mixed> $values 键必须为字符串（与 PSR-16 键规范一致）
     */
    public function setMultiple($values, $ttl = null): bool
    {
        // 先整体校验所有键：任何一个非法就整体失败，不写入任何一条
        $normalized = [];
        foreach ($values as $key => $value) {
            $normalized[KeyValidator::normalize($key)] = $value;
        }

        $expire = $this->currentTime() + $this->ttlSeconds($ttl);

        foreach ($normalized as $key => $value) {
            $this->values[$key] = [
                self::KEY_DATA => $value,
                self::KEY_EXPIRE => $expire,
            ];
        }

        if (count($this->values) > $this->capacity) {
            $this->purge();
        }

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function deleteMultiple($keys): bool
    {
        $keys = KeyValidator::normalizeKeys($keys);

        foreach ($keys as $key) {
            unset($this->values[$key]);
        }

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function has($key): bool
    {
        $key = KeyValidator::normalize($key);
        if (!array_key_exists($key, $this->values)) {
            return false;
        }
        $result = $this->values[$key];

        return $this->currentTime() < $result[self::KEY_EXPIRE];
    }

    private function ttlSeconds(\DateInterval|int|null $ttl): int
    {
        if ($ttl instanceof \DateInterval) {
            // 使用注入时钟计算，保证 DateInterval TTL 与其它路径一致可测
            $now = $this->currentTime();

            return (new \DateTimeImmutable('@'.$now))->add($ttl)->getTimestamp() - $now;
        }

        return $ttl ?? $this->ttl;
    }
}
