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

use kuiper\cache\ArrayCache;
use Redis;

class RedisDriver extends AbstractDriver
{
    public const GROUP_KEY_PREFIX = 'group.';

    private \Redis $redis;

    private string $prefix = '';
    private ArrayCache $keyCache;

    /**
     * @var bool|string[] 允许反序列化的类，默认 true 与 symfony/cache 策略一致
     */
    private bool|array $allowedClasses = true;

    protected function setOptions(array $options = []): void
    {
        if (!isset($options['redis'])) {
            throw new \InvalidArgumentException('redis is required');
        }
        $redis = $options['redis'];
        if (!$redis instanceof \Redis) {
            throw new \InvalidArgumentException('redis option must be an instance of '.\Redis::class);
        }
        $this->redis = $redis;
        $prefix = $options['prefix'] ?? '';
        $this->prefix = is_string($prefix) ? $prefix : '';
        $allowedClasses = $options['allowed_classes'] ?? true;
        if (is_array($allowedClasses)) {
            /** @var array<int, string> $classNames */
            $classNames = array_values(array_filter($allowedClasses, 'is_string'));
            $this->allowedClasses = $classNames;
        } else {
            $this->allowedClasses = true === $allowedClasses;
        }
        $this->keyCache = new ArrayCache(100);
    }

    public function getData(string $key): array
    {
        $data = $this->redis->get($this->makeKeyString($key));
        if (!is_string($data)) {
            return [];
        }

        try {
            $unserialized = unserialize($data, ['allowed_classes' => $this->allowedClasses]);

            return is_array($unserialized) ? $unserialized : [];
        } catch (\Exception $e) {
            // 反序列化失败，返回空数组
            return [];
        }
    }

    public function storeData(string $key, mixed $data, int $expiration): bool
    {
        try {
            $store = serialize(['data' => $data, 'expiration' => $expiration]);
            $ttl = $expiration - time();

            // Prevent us from even passing a negative ttl'd item to redis,
            // since it will just round up to zero and cache forever.
            if ($ttl < 1) {
                return true;
            }

            return $this->redis->setex($this->makeKeyString($key), $ttl, $store);
        } catch (\Exception $e) {
            // 序列化或 Redis 操作失败
            return false;
        }
    }

    public function clear(?string $key = null): bool
    {
        if (is_null($key)) {
            return true;
        }

        $redis = $this->redis;
        $keyReal = $this->makeKeyString($key);
        $redis->del($keyReal); // remove direct item.
        if ($this->isGroupKey($key)) {
            $keyString = $this->makeKeyString($key, true);
            $this->keyCache->delete($keyString);
            $redis->incr($keyString); // increment index for children items
        }

        return true;
    }

    public function purge(): bool
    {
        return true;
    }

    /**
     * 生成层级化的 Redis 键。
     *
     * 设计说明：
     * 1. 层级化存储：使用 ::: 分隔层级（例如：cache:::name:::sub）
     * 2. 索引机制：每个层级都有对应的索引键（:pathdb::cache:::name）
     * 3. MD5 哈希：最终的键名使用 MD5 避免冲突和键名过长
     * 4. 一级 key 优化：对于一级 key（无 / 分隔）直接 MD5，不创建索引
     *
     * 为什么一级 key 不做索引？
     * - 一级 key 不需要支持级联删除（delete(key/sub)）
     * - 减少内存占用（无需存储额外的索引键）
     * - 提高性能（减少一次 Redis 查询）
     *
     * 级联删除机制：
     * - 当删除 'path/to/key' 时，会递增 ':pathdb::cache:::path' 的索引值
     * - 所有以 'path/' 开头的子键会自动失效（索引不匹配）
     * - 这是一种轻量级的级联删除实现
     *
     * @param string $key  原始键名（例如：'path/to/key'）
     * @param bool   $path 是否返回路径键（用于索引），默认返回数据键
     *
     * @return string 最终的 Redis 键
     *
     * 示例：
     * - makeKeyString('simple') → prefix . md5(md5('simple'))
     * - makeKeyString('path/to/key') → prefix . md5(md5('path')_md5('to')_md5('key'))
     * - makeKeyString('group.path/to/key') → md5('cache:::path_1:::to_2:::key_3')
     * - makeKeyString('group.path/to/key', true) → md5(':pathdb::cache:::path')
     */
    protected function makeKeyString(string $key, bool $path = false): string
    {
        $keyString = 'cache:::';
        $pathKey = ':pathdb::';
        $nodeList = self::normalizeKeys($key);
        if (!$path && !$this->isGroupKey($key)) {
            // 普通键：全部分段都参与键名计算，避免 'a/b' 与 'a'（同首段键）映射到同一个 Redis 键。
            // 分段是定长的 md5 十六进制串（段首可能带 '@' 标记），用 '_' 拼接不会产生歧义；
            // 单段键的拼接结果就是该段本身，键名与历史完全一致，已有缓存不会失效。
            return $this->prefix.md5(implode('_', $nodeList));
        }

        $redis = $this->redis;
        foreach ($nodeList as $i => $name) {
            // a. cache:::name
            // b. cache:::name0:::sub
            $keyString .= $name;

            // a. :pathdb::cache:::name
            // b. :pathdb::cache:::name0:::sub
            $pathKey = ':pathdb::'.$keyString;
            $pathKey = $this->prefix.md5($pathKey);

            if ($this->keyCache->has($pathKey)) {
                $index = $this->keyCache->get($pathKey);
            } else {
                $index = $redis->get($pathKey);
                $this->keyCache->set($pathKey, $index);
            }

            // a. cache:::name0:::
            // b. cache:::name0:::sub1:::
            $keyString .= '_'.(is_scalar($index) ? (string) $index : '').':::';
        }

        return $path ? $pathKey : $this->prefix.md5($keyString);
    }

    /**
     * @param string|callable(string): string $hash
     *
     * @return array<int, string>
     */
    public static function normalizeKeys(string $key, string|callable $hash = 'md5')
    {
        $keys = explode('/', $key);
        $pKey = [];
        $hashFn = static fn (string $value): string => is_callable($hash) ? (string) $hash($value) : hash($hash, $value);
        foreach ($keys as $keyPiece) {
            if ('' === $keyPiece) {
                continue;
            }
            $prefix = str_starts_with($keyPiece, '@') ? '@' : '';
            $pKeyPiece = $prefix.$hashFn($keyPiece);
            $pKey[] = $pKeyPiece;
        }

        return $pKey;
    }

    private function isGroupKey(string $key): bool
    {
        return str_starts_with($key, self::GROUP_KEY_PREFIX);
    }
}
