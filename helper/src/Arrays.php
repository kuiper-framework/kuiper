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

class Arrays
{
    /**
     * 将任意值转换为合法的数组键。
     *
     * 转换规则与 PHP 数组键的隐式转换保持一致：bool/float/null 分别转换为
     * int/int/''；数组和无法转换的对象作为键使用时 PHP 会抛出 TypeError，
     * 这里保持相同行为。
     */
    public static function toArrayKey(mixed $key): int|string
    {
        if (is_int($key) || is_string($key)) {
            return $key;
        }
        if (null === $key) {
            return '';
        }
        if (is_bool($key)) {
            return $key ? 1 : 0;
        }
        if (is_float($key)) {
            return (int) $key;
        }

        throw new \TypeError('Illegal offset type: '.get_debug_type($key));
    }

    /**
     * @param array<mixed> $arr
     */
    public static function isEmpty(\Countable|array|null $arr): bool
    {
        return !isset($arr) || 0 === count($arr);
    }

    /**
     * @param array<mixed> $arr
     */
    public static function isNotEmpty(\Countable|array|null $arr): bool
    {
        return isset($arr) && count($arr) > 0;
    }

    /**
     * Collects value from array.
     *
     * @param iterable<int|string, mixed> $arr
     * @param string|int                  $name
     *
     * @return array<mixed>
     */
    public static function pull(iterable $arr, string|int $name): array
    {
        $ret = [];
        foreach ($arr as $elem) {
            if (is_object($elem)) {
                $method = 'get'.$name;
                if (method_exists($elem, $method)) {
                    $ret[] = $elem->$method();
                } else {
                    $ret[] = null;
                }
            } elseif (is_array($elem)) {
                $ret[] = $elem[$name] ?? null;
            } else {
                $ret[] = null;
            }
        }

        return $ret;
    }

    /**
     * @param iterable<int|string, mixed> $arr
     *
     * @return array<mixed>
     */
    public static function pullField(iterable $arr, string $name): array
    {
        $ret = [];
        foreach ($arr as $elem) {
            if (is_object($elem) && isset($elem->$name)) {
                $ret[] = $elem->$name;
            } else {
                $ret[] = null;
            }
        }

        return $ret;
    }

    /**
     * Creates associated array.
     *
     * 第二参数为字符串时按字段名解释；只有非字符串的 callable（Closure、
     * 可调用对象）才作为回调执行。字符串不能当作 callable：PHP 内置函数名
     * （sort/date/key 等）本身就是合法 callable，字段名恰好叫 sort 时会把
     * 元素当参数传给内置函数，产生错误结果或 TypeError.
     *
     * @param iterable<mixed, mixed> $arr
     * @param callable|string        $name
     *
     * @return array<mixed>
     */
    public static function assoc(iterable $arr, callable|string $name): array
    {
        $ret = [];

        foreach ($arr as $elem) {
            if (!is_string($name)) {
                $ret[$name($elem)] = $elem;
            } elseif (is_object($elem)) {
                $method = 'get'.$name;
                if (method_exists($elem, $method)) {
                    $ret[$elem->$method()] = $elem;
                }
            } elseif (is_array($elem)) {
                $ret[self::toArrayKey($elem[$name] ?? null)] = $elem;
            }
        }

        return $ret;
    }

    /**
     * @param iterable<int|string, mixed> $arr
     *
     * @return array<mixed>
     */
    public static function assocByField(iterable $arr, string $name): array
    {
        return self::assoc($arr, static function ($item) use ($name) {
            if (is_object($item) && isset($item->$name)) {
                return $item->$name;
            }

            return null;
        });
    }

    /**
     * @param iterable<mixed> $arr
     *
     * @return array<mixed>
     */
    public static function toMap(iterable $arr, callable|string $name): array
    {
        return self::assoc($arr, $name);
    }

    /**
     * 第二参数为字符串时按字段名解释（与 assoc() 相同的约定：字符串不作
     * callable 执行，避免内置函数名撞上字段名）.
     *
     * @template T
     *
     * @param iterable<T> $arr
     *
     * @return array<array-key, array<int, T>>
     */
    public static function groupBy(iterable $arr, callable|string $groupBy): array
    {
        $ret = [];
        foreach ($arr as $elem) {
            // 用副本做类型判断，避免窄化 $elem 导致返回值类型丢失模板参数
            $item = $elem;
            $key = null;
            if (!is_string($groupBy)) {
                $key = $groupBy($item);
            } elseif (is_object($item)) {
                $method = 'get'.$groupBy;
                if (method_exists($item, $method)) {
                    $key = $item->$method();
                }
            } elseif (is_array($item)) {
                $key = $item[$groupBy] ?? null;
            }
            if (null === $key || is_scalar($key)) {
                $ret[self::toArrayKey($key)][] = $elem;
            } else {
                $groupByLabel = is_callable($groupBy) ? 'callable' : $groupBy;
                throw new \InvalidArgumentException("Cannot group by key '$groupByLabel', support only scalar type, got ".get_debug_type($key));
            }
        }

        return $ret;
    }

    /**
     * @param iterable<int|string, mixed> $arr
     *
     * @return array<mixed>
     */
    public static function groupByField(iterable $arr, string $groupBy): array
    {
        $ret = [];
        foreach ($arr as $elem) {
            if (is_object($elem) && isset($elem->$groupBy)) {
                $key = $elem->$groupBy;
            } else {
                $key = null;
            }
            if (null === $key || is_scalar($key)) {
                $ret[self::toArrayKey($key)][] = $elem;
            } else {
                $groupByLabel = $groupBy;
                throw new \InvalidArgumentException("Cannot group by key '$groupByLabel', support only scalar type, got ".get_debug_type($key));
            }
        }

        return $ret;
    }

    /**
     * Excludes key in given keys.
     *
     * @param array<int|string> $excludedKeys
     * @param array<mixed>      $arr
     *
     * @return array<mixed>
     */
    public static function exclude(array $arr, array $excludedKeys): array
    {
        return array_diff_key($arr, array_flip($excludedKeys));
    }

    /**
     * Changes key name.
     *
     * @param array<mixed> $arr
     * @param array<mixed> $columnMap
     *
     * @return array<mixed>
     */
    public static function rename(array $arr, array $columnMap): array
    {
        $ret = $arr;
        foreach ($columnMap as $key => $newKey) {
            if (array_key_exists($key, $arr)) {
                unset($ret[$key]);
                $ret[self::toArrayKey($newKey)] = $arr[$key];
            }
        }

        return $ret;
    }

    /**
     * @param array<mixed> $arr
     *
     * @return array<mixed>
     */
    public static function flatten(array $arr, int $depth = 1, bool $keepKeys = false): array
    {
        if (empty($arr) || $depth < 1) {
            return $arr;
        }
        if (1 === $depth) {
            $items = [];
            foreach ($arr as $item) {
                if (!is_array($item)) {
                    throw new \InvalidArgumentException('element type is not array');
                }
                $items[] = $keepKeys ? $item : array_values($item);
            }

            return array_merge(...$items);
        }

        $items = [];
        foreach ($arr as $item) {
            if (!is_array($item)) {
                throw new \InvalidArgumentException('element type is not array');
            }
            $items[] = self::flatten($item, $depth - 1, $keepKeys);
        }

        return array_merge(...$items);
    }

    /**
     * Create array with given keys.
     *
     * @param mixed        $arr
     * @param array<mixed> $includedKeys
     *
     * @return array<mixed>
     */
    /**
     * @param array<mixed> $includedKeys
     *
     * @return array<string, mixed>
     */
    public static function select(mixed $arr, array $includedKeys): array
    {
        $ret = [];
        if (is_object($arr)) {
            if ($arr instanceof \ArrayAccess) {
                foreach ($includedKeys as $key) {
                    if ($arr->offsetExists($key)) {
                        $ret[self::toArrayKey($key)] = $arr[$key];
                    }
                }
            } else {
                foreach ($includedKeys as $name) {
                    if (!is_string($name)) {
                        continue;
                    }
                    $method = 'get'.$name;
                    if (method_exists($arr, $method)) {
                        $ret[$name] = $arr->$method();
                    }
                }
            }
        } else {
            foreach ($includedKeys as $key) {
                if ((is_string($key) || is_int($key)) && is_array($arr) && array_key_exists($key, $arr)) {
                    $ret[$key] = $arr[$key];
                }
            }
        }

        return $ret;
    }

    /**
     * Create array with given keys.
     *
     * @param object|array $arr
     * @param array<mixed> $arr
     * @param array<mixed> $includedKeys
     *
     * @return array<mixed>
     */
    public static function selectField(object|array $arr, array $includedKeys): array
    {
        $ret = [];
        foreach ($includedKeys as $name) {
            if (is_object($arr) && isset($arr->$name)) {
                $ret[self::toArrayKey($name)] = $arr->$name;
            } elseif (is_array($arr)) {
                $key = self::toArrayKey($name);
                if (isset($arr[$key])) {
                    $ret[$key] = $arr[$key];
                }
            }
        }

        return $ret;
    }

    /**
     * Filter null value.
     *
     * @param array<mixed> $arr
     *
     * @return array<mixed>
     */
    public static function filter(array $arr): array
    {
        return array_filter($arr, static function ($elem): bool {
            return isset($elem);
        });
    }

    /**
     * @param iterable<string, mixed> $attributes
     */
    public static function assign(object $bean, iterable $attributes, bool $onlyPublic = true): object
    {
        if ($bean instanceof \ArrayAccess) {
            foreach ($attributes as $name => $val) {
                $bean[$name] = $val;
            }
        } else {
            $properties = get_object_vars($bean);
            $failed = [];
            foreach ($attributes as $name => $val) {
                if (array_key_exists($name, $properties)) {
                    // Dynamic property assignment - PHPStan cannot infer type
                    $bean->{$name} = $val;
                } elseif (method_exists($bean, $method = 'set'.Text::camelCase($name))) {
                    // Dynamic method call - PHPStan cannot infer method signature
                    $bean->$method($val);
                } elseif (!$onlyPublic) {
                    $failed[$name] = $val;
                }
            }
            if (!$onlyPublic && !empty($failed)) {
                try {
                    $class = new \ReflectionClass($bean);
                    foreach ($failed as $name => $val) {
                        if (!$class->hasProperty($name)) {
                            continue;
                        }
                        $property = $class->getProperty($name);
                        $property->setValue($bean, $val);
                    }
                } catch (\ReflectionException $e) {
                    trigger_error('Cannot assign attributes to bean: '.$e->getMessage());
                }
            }
        }

        return $bean;
    }

    /**
     * @return array<mixed>
     */
    public static function toArray(object $bean, bool $includeGetters = true, bool $snakeCaseKey = false, bool $recursive = false): array
    {
        $properties = get_object_vars($bean);
        if ($includeGetters) {
            try {
                $class = new \ReflectionClass($bean);
                foreach ($class->getMethods() as $method) {
                    if ($method->isStatic() || !$method->isPublic()) {
                        continue;
                    }
                    if (0 === $method->getNumberOfParameters()
                        && preg_match('/^(get|is|has)(.+)/', $method->getName(), $matches)) {
                        $properties[lcfirst($matches[2])] = $method->invoke($bean);
                    }
                }
            } catch (\ReflectionException $e) {
                trigger_error('Cannot convert bean to array: '.$e->getMessage());
            }
        }
        if ($snakeCaseKey) {
            $properties = self::snakeCaseKeys($properties);
        }
        if ($recursive) {
            $properties = self::recursiveToArray($properties, $includeGetters, $snakeCaseKey);
        }

        return $properties;
    }

    /**
     * @param array<mixed> $values
     *
     * @return array<mixed>
     */
    private static function recursiveToArray(array $values, bool $includeGetters, bool $snakeCaseKey): array
    {
        foreach ($values as $key => $val) {
            if (is_object($val)) {
                $values[$key] = self::toArray($val, $includeGetters, $snakeCaseKey, true);
            } elseif (is_array($val)) {
                $values[$key] = self::recursiveToArray($val, $includeGetters, $snakeCaseKey);
            }
        }

        return $values;
    }

    /**
     * Merges two or more arrays into one recursively.
     * If each array has an element with the same string key value, the latter
     * will overwrite the former (different from array_merge_recursive).
     * Recursive merging will be conducted if both arrays have an element of array
     * type and are having the same key.
     * For integer-keyed elements, the elements from the latter array will
     * be appended to the former array.
     *
     * Borrow from yii\helper\ArrayHelper
     *
     * @param array<mixed> $args arrays to be merged
     *
     * @return array<mixed> the merged array (the original arrays are not changed.)
     */
    public static function merge(...$args): array
    {
        $res = array_shift($args);
        if (!is_array($res)) {
            $res = [];
        }
        while (!empty($args)) {
            $next = array_shift($args);
            if (!is_array($next)) {
                continue;
            }
            foreach ($next as $k => $v) {
                if (is_int($k)) {
                    if (isset($res[$k])) {
                        $res[] = $v;
                    } else {
                        $res[$k] = $v;
                    }
                } elseif (is_array($v) && isset($res[$k]) && is_array($res[$k])) {
                    $res[$k] = self::merge($res[$k], $v);
                } else {
                    $res[$k] = $v;
                }
            }
        }

        return $res;
    }

    /**
     * Applies the callback to the keys of given array.
     *
     * @param array<mixed> $arr
     *
     * @return array<mixed>
     */
    public static function mapKeys(array $arr, callable $callback): array
    {
        $result = [];
        foreach ($arr as $key => $value) {
            $result[$callback($key)] = $value;
        }

        return $result;
    }

    /**
     * @param array<mixed> $arr
     *
     * @return array<mixed>
     */
    public static function snakeCaseKeys(array $arr): array
    {
        return self::mapKeys($arr, [Text::class, 'snakeCase']);
    }
}
