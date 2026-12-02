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

use kuiper\cache\stash\AllowedClassesResolver;
use kuiper\cache\stash\IncompleteClassDetector;
use kuiper\helper\Text;

class Ephemeral extends AbstractDriver
{
    /**
     * 合法选项键名（对外统一 snake_case，与 RedisDriver 的 allowed_classes /
     * index_cache_ttl 同风格；驱动内部属性保持 camelCase）.
     */
    private const OPTION_KEYS = ['max_items', 'serialize', 'fill_rate', 'max_lifetime', 'time_factory', 'allowed_classes'];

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
     * @var bool|list<string> 允许反序列化的类，默认 true 与 symfony/cache 策略一致。
     *                        列表元素可为精确类名，或以 "*" 结尾的通配命名空间前缀
     *                        （如 "App\Dto\*"，见 {@see AllowedClassesResolver}）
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
        $options = $this->normalizeOptions($options);
        if (isset($options['max_items'])) {
            $maxItems = $options['max_items'];
            $this->maxItems = is_numeric($maxItems) ? (int) $maxItems : $this->maxItems;
        }
        if (isset($options['serialize'])) {
            $this->serialized = (bool) $options['serialize'];
        }
        // 白名单解析统一在 resolveAllowedClasses 内完成
        $this->allowedClasses = $this->resolveAllowedClasses($options);
        if (isset($options['fill_rate'])) {
            $fillRate = $options['fill_rate'];
            $this->fillRate = is_scalar($fillRate) ? (float) $fillRate : $this->fillRate;
        }
        if (isset($options['max_lifetime'])) {
            $maxLifetime = $options['max_lifetime'];
            $this->maxLifetimeSeconds = is_scalar($maxLifetime) ? (int) $maxLifetime : $this->maxLifetimeSeconds;
        }
        if (isset($options['time_factory'])) {
            $timeFactory = $options['time_factory'];
            if (is_callable($timeFactory)) {
                $this->timeFactory = $timeFactory;
            } else {
                $this->timeFactory = 'time';
            }
        } else {
            $this->timeFactory = 'time';
        }
    }

    /**
     * 选项键名统一为 snake_case，并拒绝未知选项.
     *
     * RedisDriver 的选项一直是 snake_case（allowed_classes、index_cache_ttl），
     * Ephemeral 此前是 camelCase——同名选项（allowed_classes）两个驱动写法
     * 不同。统一后配置面/驱动构造参数一律 snake_case，v0.9 早期的 camelCase
     * 键名保留为兼容别名：仍然生效，但触发 E_USER_DEPRECATED 提示迁移；
     * 同名的两种写法同时出现时以 snake_case 为准.
     *
     * 未知选项在装配期显式抛 InvalidArgumentException（与 swoole 包的
     * PoolConfig 一致）：静默忽略会让用户误以为配置已生效——拼错的键名
     * （如 maxItems 写成 max_item）会让容量/白名单等设置形同虚设.
     *
     * @param array<mixed> $options
     *
     * @return array<mixed> 键名统一为 snake_case 的选项
     *
     * @throws \InvalidArgumentException 未知选项
     */
    private function normalizeOptions(array $options): array
    {
        $normalized = [];
        foreach ($options as $key => $value) {
            $snakeKey = Text::snakeCase((string) $key);
            if (!in_array($snakeKey, self::OPTION_KEYS, true)) {
                throw new \InvalidArgumentException(sprintf('Unknown Ephemeral option: "%s"', $key));
            }
            if ((string) $key !== $snakeKey) {
                @trigger_error(
                    sprintf('Ephemeral option "%s" is deprecated, use "%s" instead', $key, $snakeKey),
                    \E_USER_DEPRECATED
                );
            }
            $normalized[$snakeKey] = $value;
        }

        return $normalized;
    }

    /**
     * 解析 allowed_classes 选项.
     *
     * @param array<mixed> $options 键名已归一为 snake_case 的选项
     *
     * @return bool|list<string>
     */
    private function resolveAllowedClasses(array $options): bool|array
    {
        if (!array_key_exists('allowed_classes', $options)) {
            return true;
        }

        $allowedClasses = $options['allowed_classes'];
        if (is_array($allowedClasses)) {
            // list 写法取值（类名列表）；map 写法 ['Foo' => true] 取键名。
            // 原实现对 map 写法做 array_values + array_filter('is_string')，
            // 得到的是空数组（值是 bool 不是 string），unserialize 随之禁止一切类
            $resolved = array_is_list($allowedClasses)
                ? array_values(array_filter($allowedClasses, 'is_string'))
                : array_keys($allowedClasses);
            // 配置错误（裸 "*"、空条目）在装配期失败，而不是每次读取时
            // 被 getData 的异常兜底吞成 miss
            AllowedClassesResolver::assertValidEntries($resolved);

            return $resolved;
        }

        return true === $allowedClasses;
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
            // 对象 __wakeup 抛出的异常则是 \Throwable：两者都要按 miss 处理。
            // 白名单含通配条目时由 resolver 扫描 payload 展开成精确类名；
            // false/true/纯精确列表原样透传，行为与此前完全一致
            try {
                $unserialized = @unserialize($data['data'], ['allowed_classes' => AllowedClassesResolver::resolve($data['data'], $this->allowedClasses)]);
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
            // 白名单外的类反序列化成 __PHP_Incomplete_Class（含嵌套在数组或
            // 对象属性里的实例）：与 RedisDriver / FileDriver 的语义一致，
            // 按 miss 处理并清除损坏条目
            if (IncompleteClassDetector::contains($data['data'])) {
                unset($this->store[$key]);

                return [];
            }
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
        if ($this->maxItems > 0 && \count($this->store) >= $this->maxItems) {
            // 容量触顶：先清理过期条目腾位，减少活跃条目被误淘汰
            $this->removeExpiredEntries();
        }
        if ($this->serialized) {
            $data = serialize($data);
        }
        if ($this->maxLifetimeSeconds > 0) {
            $expiration = min($expiration, $this->currentTime() + $this->maxLifetimeSeconds);
        }

        $this->store[$key] = ['data' => $data, 'expiration' => $expiration];

        // 写入后超过容量上限：按 fillRate 保留最新的条目（批量收缩摊销淘汰
        // 成本）。裁剪必须发生在写入后——此前「写入前 purge、恰好触顶时不
        // 裁剪」会把 capacity+1 条的状态留在池里，直到下一次写入才回落
        if ($this->maxItems > 0 && \count($this->store) > $this->maxItems) {
            $this->store = array_slice($this->store, -$this->evictionKeepCount(), null, true);
        }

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
        $this->removeExpiredEntries();

        if ($this->maxItems > 0 && \count($this->store) > $this->maxItems) {
            // 仍超过容量上限时按 fillRate 收缩（maxItems=0 表示不限制容量，
            // 不做淘汰）
            $this->store = array_slice($this->store, -$this->evictionKeepCount(), null, true);
        }

        return true;
    }

    /**
     * 移除全部过期条目.
     */
    private function removeExpiredEntries(): void
    {
        $now = $this->currentTime();
        foreach ($this->store as $itemKey => $item) {
            if ($item['expiration'] <= $now) {
                unset($this->store[$itemKey]);
            }
        }
    }

    /**
     * 触顶收缩时保留的条目数：maxItems * fillRate，夹在 [1, maxItems].
     *
     * 下限 1：fillRate=0（或过小）时乘积为 0，array_slice(x, -0) 会保留
     * 全部条目——等于永不淘汰（容量上限随之失效）；上限 maxItems：
     * fillRate >= 1 时也不能顶掉容量上限本身.
     */
    private function evictionKeepCount(): int
    {
        return max(1, min($this->maxItems, (int) ($this->maxItems * $this->fillRate)));
    }
}
