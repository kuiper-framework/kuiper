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
use Swoole\Table;

/**
 * A cache storage based on swoole table.
 */
class SwooleTableCache implements CacheInterface
{
    public const KEY_DATA = 'data';
    public const KEY_EXPIRES = 'expires';

    private Table $table;

    /**
     * @var int Original capacity for table recreation
     */
    private readonly int $capacity;

    /**
     * @var int Original data size for table recreation
     */
    private readonly int $dataSize;

    /**
     * @param int           $ttl
     * @param int           $capacity       number of entries to save
     * @param int           $size           data column size in bytes, must fit the *serialized* value
     *                                      （Swoole Table 对超长字符串会静默截断，size 需按序列化后长度评估）
     * @param bool|string[] $allowedClasses classes allowed during unserialize, default true (symfony/cache strategy)
     */
    public function __construct(
        private readonly int $ttl = 60,
        int $capacity = 1024,
        int $size = 512,
        private readonly bool|array $allowedClasses = true,
    ) {
        $this->capacity = $capacity;
        $this->dataSize = $size;
        $this->table = $this->createTable($capacity, $size);
    }

    /**
     * Create a new Swoole Table with the specified configuration.
     */
    private function createTable(int $capacity, int $size): Table
    {
        $table = new Table($capacity);
        $table->column(self::KEY_DATA, Table::TYPE_STRING, $size);
        $table->column(self::KEY_EXPIRES, Table::TYPE_INT, 4);
        $table->create();

        return $table;
    }

    /**
     * @return Table
     */
    public function getTable(): Table
    {
        return $this->table;
    }

    /**
     * @return int
     */
    public function getTtl(): int
    {
        return $this->ttl;
    }

    /**
     * {@inheritdoc}
     */
    public function get(string $key, mixed $default = null): mixed
    {
        KeyValidator::assertValid($key);

        /** @var array{data: mixed, expires: int}|false $result */
        $result = $this->table->get($key);
        $data = $result[self::KEY_DATA] ?? null;
        if ($result && is_string($data) && time() < $result[self::KEY_EXPIRES]) {
            $value = $this->unserialize($data);
            // unserialize 对损坏数据返回 false 并抛 warning（不抛异常）：
            // 数据列超长被 Swoole 截断就是这种情形，此时应视为 miss 返回默认值，
            // 而不是把 false 当作命中值返回给调用方
            if (false === $value && 'b:0;' !== $data) {
                $this->table->del($key);

                return $default;
            }

            return $value;
        }

        return $default;
    }

    /**
     * {@inheritdoc}
     */
    public function set(string $key, mixed $value, int|\DateInterval|null $ttl = null): bool
    {
        KeyValidator::assertValid($key);

        $serialized = $this->serialize($value);
        // Swoole Table 对超长字符串会静默截断，导致后续 unserialize 失败、数据损坏，
        // 必须在写入前拒绝并如实报告失败
        if (\strlen($serialized) > $this->dataSize) {
            return false;
        }

        $this->table->set($key, [
            self::KEY_DATA => $serialized,
            self::KEY_EXPIRES => time() + $this->ttlSeconds($ttl),
        ]);

        return true;
    }

    protected function serialize(mixed $value): string
    {
        return \serialize($value);
    }

    /**
     * Unserialize data.
     *
     * 默认策略与 symfony/cache 一致：允许反序列化所有类。
     * 如需更严格的安全策略，可传入 $allowedClasses 白名单或 false。
     *
     * @see https://www.php.net/manual/en/function.unserialize.php
     */
    protected function unserialize(string $data): mixed
    {
        return \unserialize($data, ['allowed_classes' => $this->allowedClasses]);
    }

    /**
     * {@inheritdoc}
     */
    public function delete(string $key): bool
    {
        KeyValidator::assertValid($key);

        $this->table->del($key);

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function clear(): bool
    {
        // 重建 Table 是最快的清空方式
        // 性能: O(1) vs O(n) 的遍历删除方式
        $this->table = $this->createTable($this->capacity, $this->dataSize);

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        // 先整体校验所有键：任何一个非法就整体失败，不做部分查询
        $keys = $this->normalizeKeys($keys);

        $result = [];
        foreach ($keys as $key) {
            $result[$key] = $this->get($key, $default);
        }

        return $result;
    }

    /**
     * {@inheritdoc}
     *
     * @param iterable<mixed> $values
     */
    public function setMultiple(iterable $values, int|\DateInterval|null $ttl = null): bool
    {
        // 先整体校验所有键：任何一个非法就整体失败，不写入任何一条
        $normalized = [];
        foreach ($values as $key => $value) {
            if (!is_string($key)) {
                continue;
            }
            KeyValidator::assertValid($key);
            $normalized[$key] = $value;
        }

        foreach ($normalized as $key => $value) {
            $this->set($key, $value, $ttl);
        }

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function deleteMultiple(iterable $keys): bool
    {
        // 先整体校验所有键：任何一个非法就整体失败，不做部分删除
        $keys = $this->normalizeKeys($keys);

        foreach ($keys as $key) {
            $this->table->del($key);
        }

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function has(string $key): bool
    {
        KeyValidator::assertValid($key);

        $expire = $this->table->get($key, self::KEY_EXPIRES);

        return isset($expire) && time() < $expire;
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
            if (!is_string($key)) {
                throw new InvalidArgumentException(sprintf('Cache key must be string or int, got %s', get_debug_type($key)));
            }
            KeyValidator::assertValid($key);
            $normalized[] = $key;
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
