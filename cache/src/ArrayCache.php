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

use kuiper\cache\stash\InvalidArgumentException;
use kuiper\cache\stash\KeyValidator;
use Psr\SimpleCache\CacheInterface;

/**
 * An in-memory cache storage which implements PSR-16.
 */
class ArrayCache implements CacheInterface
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
        $key = $this->normalizeKey($key);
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
        $key = $this->normalizeKey($key);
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
        unset($this->values[$this->normalizeKey($key)]);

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
     * {@inheritdoc}
     */
    public function getMultiple($keys, $default = null): iterable
    {
        // 先整体校验所有键：任何一个非法就整体失败，不做部分查询
        $keys = $this->normalizeKeys($keys);

        // 批量获取优化：一次性检查所有键的过期时间，减少函数调用开销
        $now = $this->currentTime();
        $values = [];

        // 预先清理过期键（仅在需要时触发）
        if (count($this->values) > $this->capacity) {
            $this->purge();
        }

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
            $normalized[$this->normalizeKey($key)] = $value;
        }

        // 批量设置优化：计算一次过期时间，批量写入后统一清理
        $expire = $this->currentTime() + $this->ttlSeconds($ttl);

        foreach ($normalized as $key => $value) {
            $this->values[$key] = [
                self::KEY_DATA => $value,
                self::KEY_EXPIRE => $expire,
            ];
        }

        // 批量写入后仅清理一次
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
        // 先整体校验所有键：任何一个非法就整体失败，不做部分删除
        $keys = $this->normalizeKeys($keys);

        // 批量删除优化：一次性删除多个键，减少函数调用开销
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
        $key = $this->normalizeKey($key);
        if (!array_key_exists($key, $this->values)) {
            return false;
        }
        $result = $this->values[$key];

        return $this->currentTime() < $result[self::KEY_EXPIRE];
    }

    /**
     * 规范化并校验缓存键.
     *
     * 与池层（PSR-6）共用同一套合法性规则（见 {@see KeyValidator}），
     * 异常同时实现 PSR-6 / PSR-16 的 InvalidArgumentException 标记接口.
     *
     * @throws InvalidArgumentException 键类型不支持或不含任何有效分段时抛出
     */
    private function normalizeKey(mixed $key): string
    {
        if (!is_string($key) && !is_int($key)) {
            throw new InvalidArgumentException(sprintf('Cache key must be string or int, got %s', get_debug_type($key)));
        }
        $key = (string) $key;
        KeyValidator::assertValid($key);

        return $key;
    }

    /**
     * 校验一组缓存键，全部合法时返回字符串键列表.
     *
     * @param iterable<mixed> $keys
     *
     * @return array<int, string>
     */
    private function normalizeKeys(iterable $keys): array
    {
        $normalized = [];
        foreach ($keys as $key) {
            $normalized[] = $this->normalizeKey($key);
        }

        return $normalized;
    }

    private function ttlSeconds(\DateInterval|int|null $ttl): int
    {
        if ($ttl instanceof \DateInterval) {
            return (new \DateTimeImmutable())->add($ttl)->getTimestamp() - time();
        }

        return $ttl ?? $this->ttl;
    }
}
