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

namespace kuiper\cache\stash;

/**
 * 检测反序列化结果里是否含有 __PHP_Incomplete_Class（含嵌套在数组/对象属性里的）.
 *
 * allowed_classes=false 或白名单外的类在反序列化后变成
 * __PHP_Incomplete_Class：这种值对业务毫无意义——属性访问只会得到
 * PHP warning + null，既不像命中也不像明确的未命中。因此命中即按未命中
 * （miss）处理，并清除损坏条目。
 *
 * 三个缓存驱动（Redis / 文件 / 内存）共用本检测器，保证三者语义一致。
 */
final class IncompleteClassDetector
{
    /**
     * 递归深度上限：防御性上限，避免异常结构导致的无限递归.
     */
    private const MAX_DEPTH = 8;

    /**
     * 载荷里是否含有 __PHP_Incomplete_Class.
     */
    public static function contains(mixed $value, int $depth = 0): bool
    {
        if ($value instanceof \__PHP_Incomplete_Class) {
            return true;
        }
        // 防御性上限：避免异常结构导致的无限递归
        if ($depth > self::MAX_DEPTH) {
            return false;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                if (self::contains($item, $depth + 1)) {
                    return true;
                }
            }

            return false;
        }
        if (is_object($value)) {
            // 任意对象的属性都要检查：只检查 stdClass 会漏掉「白名单内的
            // 对象里嵌套着白名单外的对象」这种最常见的组合
            foreach (self::properties($value) as $item) {
                if (self::contains($item, $depth + 1)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * 对象的全部属性（含 protected/private）.
     *
     * 用 (array) 强转而不是 get_object_vars()：后者在类外部只能拿到
     * public 属性，漏检私有属性里的不完整类会让业务代码拿到「哑对象」
     * 而不是明确的 miss。(array) 强转对任意对象都安全（不抛异常、
     * 不触发魔术方法），Closure 等特殊对象会得到空属性表.
     *
     * @return array<array-key, mixed>
     */
    private static function properties(object $object): array
    {
        return (array) $object;
    }
}
