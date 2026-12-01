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

namespace kuiper\helper;

/**
 * Access array use key separated by dot(.) :.
 *
 *     $array = Properties::create([
 *          'redis' => [
 *              'host' => 'localhost'
 *          ]
 *     ]);
 *     echo $array->get('redis.host');   // 'localhost'
 */
/**
 * 支持 dot 分隔的嵌套键以及 list[0] 形式的数字索引键，因此键类型为 int|string.
 *
 * @extends \ArrayIterator<int|string, mixed>
 */
final class Config extends \ArrayIterator implements ConfigInterface
{
    private const PLACEHOLDER_REGEXP = '#\{([^{}]+)}#';

    private function __construct()
    {
        parent::__construct([]);
    }

    /**
     * 属性读取：与 get() 不同，嵌套节点返回子 Config 对象以支持
     * `$config->application->redis->merge([...])` 这样的链式访问；
     * 需要纯数组时请用 get()/toArray().
     */
    public function __get(string $name): mixed
    {
        return $this[$name] ?? null;
    }

    public function __set(string $name, mixed $value): void
    {
        throw new \BadMethodCallException('Use Config::set() instead of property assignment');
    }

    public function __isset(string $name): bool
    {
        return isset($this[$name]);
    }

    /**
     * 取出配置值交给回调处理（不返回新实例，本对象是可变的）.
     */
    public function with(string $key, callable $call): void
    {
        $call($this->getValue($key));
    }

    /**
     * {@inheritdoc}
     */
    public function has(string $key): bool
    {
        return null !== $this->getValue($key);
    }

    /**
     * {@inheritdoc}
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $value = $this->getValue($key);
        if ($value instanceof self) {
            return $value->toArray();
        }

        return $value ?? $default;
    }

    /**
     * {@inheritDoc}
     */
    public function set(string $key, mixed $value): void
    {
        $this->setValue($key, $value);
    }

    /**
     * 取值规则与 PHP 的 (int)/(float)/(bool) 强制转换一致；仅当键不存在时返回 $default.
     */
    public function getInt(string $key, int $default = 0): int
    {
        return self::toInteger($this->get($key, $default));
    }

    public function getFloat(string $key, float $default = 0.0): float
    {
        return self::toFloat($this->get($key, $default));
    }

    public function getBool(string $key, bool $default = false): bool
    {
        return self::toBoolean($this->get($key, $default));
    }

    public function getString(string $key, string $default = ''): string
    {
        return self::toString($this->get($key, $default));
    }

    /**
     * @deprecated 与 getFloat() 实现完全相同（都走 toFloat()），语义无差异；
     *             保留仅为兼容，请改用 {@see getFloat()}
     */
    public function getNumber(string $key, float $default = 0): float
    {
        return self::toFloat($this->get($key, $default));
    }

    /**
     * 与 (int) 强制转换语义一致.
     */
    private static function toInteger(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        if (is_float($value) || is_string($value)) {
            return (int) $value;
        }
        if (is_array($value)) {
            return [] === $value ? 0 : 1;
        }

        return null === $value ? 0 : 1;
    }

    /**
     * 与 (float) 强制转换语义一致.
     */
    private static function toFloat(mixed $value): float
    {
        if (is_float($value)) {
            return $value;
        }
        if (is_int($value) || is_string($value) || is_bool($value)) {
            return (float) $value;
        }
        if (is_array($value)) {
            return [] === $value ? 0.0 : 1.0;
        }

        return null === $value ? 0.0 : 1.0;
    }

    /**
     * 与 (bool) 强制转换语义一致.
     */
    private static function toBoolean(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return 0 !== $value;
        }
        if (is_string($value)) {
            return '' !== $value && '0' !== $value;
        }
        if (is_array($value)) {
            return [] !== $value;
        }

        return null !== $value;
    }

    /**
     * 与 (string) 强制转换语义一致；数组和不可字符串化的对象没有字符串形式，返回空串.
     */
    private static function toString(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value) || is_bool($value)) {
            return (string) $value;
        }
        if ($value instanceof \Stringable) {
            return $value->__toString();
        }

        return '';
    }

    /**
     * @return array{0: string|int, 1: string|null}
     */
    private function parseKey(string $key): array
    {
        $pos = strpos($key, '.');
        $posBracket = strpos($key, '[');
        if (false === $pos && false === $posBracket) {
            return [$key, null];
        }
        if (false !== $posBracket && (false === $pos || $posBracket < $pos)) {
            if (0 === $posBracket) {
                $posRight = strpos($key, ']');
                if (false === $posRight) {
                    throw new \InvalidArgumentException("invalid key $key");
                }
                $current = (int) substr($key, 1, $posRight - 1);
                $rest = substr($key, $posRight + 1);
                if ('' !== $rest && str_starts_with($rest, '.')) {
                    $rest = substr($rest, 1);
                }
            } else {
                $current = substr($key, 0, $posBracket);
                $rest = substr($key, $posBracket);
            }
        } else {
            // 走到这里说明 $pos 一定不是 false（否则前面 bracket 分支已命中），
            // 静态分析可以证明该 else 分支不可达
            $current = substr($key, 0, $pos);
            $rest = substr($key, $pos + 1);
        }

        return [$current, $rest];
    }

    private function getValue(string $key): mixed
    {
        [$current, $rest] = $this->parseKey($key);
        if (!isset($this[$current])) {
            return null;
        }
        if (empty($rest)) {
            return $this[$current] ?? null;
        }

        if ($this[$current] instanceof self) {
            return $this[$current]->getValue($rest);
        }

        return null;
    }

    private function setValue(string $key, mixed $value): void
    {
        [$current, $rest] = $this->parseKey($key);
        if (empty($rest)) {
            $this[$current] = $this->createItem($value);

            return;
        }
        if (!isset($this[$current]) || !$this[$current] instanceof self) {
            $this[$current] = self::create();
        }
        // 赋值后 $this[$current] 一定是 self（原来不存在或不为 self 时已被覆盖），
        // 再次 instanceof 检查是不可达分支，直接调用即可
        $this[$current]->setValue($rest, $value);
    }

    /**
     * {@inheritDoc}
     *
     * @param array<mixed> $other
     */
    public function replace(array $other): void
    {
        foreach ($other as $key => $value) {
            if (!isset($value)) {
                if (isset($this[$key])) {
                    unset($this[$key]);
                }
                continue;
            }
            if (!is_array($value)
                || !isset($this[$key])
                || !$this[$key] instanceof self
                || $this->isIndexBasedArray($value)
            ) {
                $this[$key] = $this->createItem($value);
            } else {
                $this[$key]->replace($value);
            }
        }
    }

    /**
     * {@inheritDoc}
     *
     * @param array<mixed> $other
     */
    public function merge(array $other): void
    {
        foreach ($other as $key => $value) {
            if (!isset($value)) {
                if (isset($this[$key])) {
                    unset($this[$key]);
                }
                continue;
            }
            if (!is_array($value) || !isset($this[$key]) || !$this[$key] instanceof self) {
                $this[$key] = $this->createItem($value);
            } elseif ($this->isIndexBasedArray($value)) {
                foreach ($value as $item) {
                    $this[$key]->append($this->createItem($item));
                }
            } else {
                $this[$key]->merge($value);
            }
        }
    }

    /**
     * {@inheritDoc}
     *
     * @param array<mixed> $other
     */
    public function mergeWhenAbsent(array $other): void
    {
        foreach ($other as $key => $value) {
            if (is_array($value) && isset($this[$key]) && $this[$key] instanceof self) {
                $this[$key]->mergeWhenAbsent($value);
            } elseif (!isset($this[$key])) {
                $this[$key] = $this->createItem($value);
            }
        }
    }

    /**
     * @return array<mixed>
     */
    public function toArray(): array
    {
        $result = [];
        foreach ($this as $key => $value) {
            if ($value instanceof self) {
                $result[$key] = $value->toArray();
            } else {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * @param array<mixed> $arr
     */
    public static function create(array $arr = []): self
    {
        $config = new self();
        foreach ($arr as $key => $value) {
            if (is_array($value)) {
                $config[$key] = self::create($value);
            } else {
                $config[$key] = $value;
            }
        }

        return $config;
    }

    public function replacePlaceholder(?callable $predicate = null): void
    {
        $this->replacePlaceholderRecursive($this, function (array $matches) {
            $name = $matches[1];
            if (!$this->has($name)) {
                throw new \InvalidArgumentException("Unknown config entry: '$name'");
            }

            return $this->get($name);
        }, $predicate);
    }

    private function replacePlaceholderRecursive(Config $properties, callable $replacer, ?callable $predicate = null, string $prefix = ''): void
    {
        $re = self::PLACEHOLDER_REGEXP;
        foreach ($properties as $key => $value) {
            if (is_string($value) && preg_match(self::PLACEHOLDER_REGEXP, $value)) {
                if (null !== $predicate && !$predicate(('' === $prefix ? '' : $prefix.'.').$key)) {
                    continue;
                }
                $fullKey = ('' === $prefix ? '' : $prefix.'.').$key;
                $current = $value;
                // 已出现过的中间值：同一值再次出现说明占位符互相引用成环，
                // 例如 a => '{b}'、b => '{a}'；不设防会让进程在启动期挂死且无任何报错
                $seenValues = [$current => true];
                do {
                    try {
                        $replaced = preg_replace_callback($re, $replacer, $current);
                    } catch (\InvalidArgumentException $e) {
                        throw new \InvalidArgumentException("Fail to replace placeholder $fullKey: ".$e->getMessage());
                    }
                    if (null === $replaced) {
                        break;
                    }
                    if ($replaced === $current) {
                        // 替换后内容未变化但仍含占位符：自引用（{a} => '{a}'），
                        // 占位符永远无法解析
                        throw new \InvalidArgumentException("Unresolvable placeholder in config entry '$fullKey'");
                    }
                    if (isset($seenValues[$replaced])) {
                        throw new \InvalidArgumentException("Circular placeholder reference in config entry '$fullKey'");
                    }
                    $seenValues[$replaced] = true;
                    $current = $replaced;
                } while (preg_match(self::PLACEHOLDER_REGEXP, $current));

                $properties[$key] = $current;
            } elseif ($value instanceof self) {
                $this->replacePlaceholderRecursive($value, $replacer, $predicate, ('' === $prefix ? '' : $prefix.'.').$key);
            }
        }
    }

    private function createItem(mixed $value): mixed
    {
        return is_array($value) ? self::create($value) : $value;
    }

    /**
     * @param array<mixed> $value
     */
    private function isIndexBasedArray(array $value): bool
    {
        if (empty($value)) {
            return true;
        }

        // 优化：使用 array_values() 检查是否为索引数组
        // 这比 O(n) 的循环检查快得多
        return array_values($value) === $value;
    }

    public function appendTo(string $key, string $value): void
    {
        $val = $this->getValue($key);
        if (null === $val) {
            $this->set($key, [$value]);
        } elseif ($val instanceof self) {
            $val->append($value);
        } else {
            throw new \InvalidArgumentException("Cannot append to non-array config entry '{$key}'");
        }
    }
}
