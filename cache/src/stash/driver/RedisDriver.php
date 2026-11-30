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
use kuiper\cache\stash\InvalidArgumentException;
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
        $this->assertValidKey($key);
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
        $this->assertValidKey($key);
        try {
            $store = serialize(['data' => $data, 'expiration' => $expiration]);
            $ttl = $expiration - time();

            if ($ttl < 1) {
                // 条目的过期时间已经过去（例如 expiresAfter(0)、expiresAt(过去的时间)）：
                // Redis 不接受 <=0 的 TTL（会被当成永久键），且条目必须立即失效。
                // 这里删除同键上可能残留的旧值，避免旧值继续可读（陈旧命中），
                // 然后返回 true —— 池中状态已与「条目已过期」的语义一致，
                // 也满足 PSR-16 set(ttl=0) 必须返回 true 的约定。
                $this->redis->del($this->makeKeyString($key));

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
            return $this->clearAll();
        }

        $this->assertValidKey($key);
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
     * 清空整个缓存池（PSR-6 的 clear() 语义）.
     *
     * 数据键被 md5 化，无法反推原始键名，因此按本驱动写出的键形态扫描清理：
     * 本驱动写出的所有 Redis 键都是 prefix + 32 位十六进制（md5 输出），
     * 既包括数据键，也包括分组索引键（:pathdb::），一并删除即可整体失效。
     *
     * 注意：prefix 为空（未配置 namespace）时，任何 32 位十六进制的键都属于本驱动，
     * 若 Redis 同时承载其它业务请务必配置 namespace 前缀隔离，避免误删。
     */
    private function clearAll(): bool
    {
        $pattern = addcslashes($this->prefix, '*?[]\\').'*';
        $iterator = null;
        do {
            $keys = $this->redis->scan($iterator, $pattern, 1000);
            if (false === $keys) {
                break;
            }
            foreach ($keys as $key) {
                if (!is_string($key)) {
                    continue;
                }
                if ($this->isDriverKey($key)) {
                    $this->redis->del($key);
                }
            }
        } while (0 !== (int) $iterator);
        // 分组索引键已被删除，本地索引缓存不能复用旧版本号
        $this->keyCache->clear();

        return true;
    }

    private function isDriverKey(string $key): bool
    {
        if (!str_starts_with($key, $this->prefix)) {
            return false;
        }

        return 1 === preg_match('/\A[0-9a-f]{32}\z/', substr($key, strlen($this->prefix)));
    }

    /**
     * PSR-6 要求非法键必须抛出 InvalidArgumentException；这里拒绝空键
     * （以及只含分隔符、没有任何有效分段的键），避免它们被 md5 成同一个键.
     *
     * @throws InvalidArgumentException 键为空或不含任何有效分段时抛出
     */
    private function assertValidKey(string $key): void
    {
        if ([] === self::normalizeKeys($key)) {
            throw new InvalidArgumentException(sprintf('Cache key "%s" is invalid: the key must contain at least one non-empty segment.', $key));
        }
    }

    /**
     * 生成 Redis 键名.
     *
     * 键名规则（prefix 为空时省略）：
     *
     * 1. 普通键（不以 "group." 开头）：prefix . md5(各分段 md5 用 '_' 拼接)。
     *    每段都参与计算；单段键的拼接结果就是该段本身，键名与历史版本一致。
     *    普通键不写入索引键，也不支持级联失效。
     *
     * 2. 分组键（以 "group." 开头）：层级化键名，每层追加
     *    md5 的段名和该层的索引版本：'cache:::<段1>_<索引1>:::<段2>_<索引2>:::…'。
     *    索引版本取自索引键 prefix . md5(':pathdb::cache:::' . <已处理层级>)，
     *    clear() 递增索引版本即可让整组子键一次性失效（级联失效）。
     *
     * @param string $key  原始键名（例如：'path/to/key'）
     * @param bool   $path 是否返回路径键（用于索引），默认返回数据键
     *
     * @return string 最终的 Redis 键
     *
     * 示例（prefix 为空时省略 prefix）：
     * - makeKeyString('simple')         → prefix . md5(md5('simple'))
     * - makeKeyString('path/to/key')    → prefix . md5(md5('path')_md5('to')_md5('key'))
     * - makeKeyString('group.foo')      → prefix . md5('cache:::' . md5('group.foo') . '_:::')
     * - makeKeyString('group.foo', true) → prefix . md5(':pathdb::cache:::' . md5('group.foo'))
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
