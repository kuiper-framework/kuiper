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
 * 把用户配置的 allowed_classes 白名单解析成 unserialize 可直接消费的形式，
 * 支持「通配命名空间前缀」条目（如 "App\Dto\*"）.
 *
 * 背景：PHP 的 unserialize 只接受 false / true / 精确类名数组，不支持通配。
 * 本类在反序列化前扫描 payload，提取其中出现的对象类名候选集，与通配
 * 前缀求交集后把展开结果作为 allowed_classes 传给 unserialize，缓存对象的
 * 使用方不必逐类列举白名单.
 *
 * 安全性论证：unserialize 只会实例化 payload 结构位置上真实出现的
 * O:<len>:"<class>" / C:<len>:"<class>" 对象名。本类的提取使用与 unserialize
 * 相同的长度定界规则，必然覆盖这些位置；藏在字符串值里的类名、私有属性
 * 名的 \0Class\0 形态即使被多提，也只是白名单里的多余条目——它们不在
 * 结构位置上，unserialize 永远不会实例化它们。因此展开后的白名单只可能
 * 「多列不会被实例化的名字」，不会放开任何超出 unserialize 原生语义的
 * 实例化路径；默认值 false 的语义也保持不变.
 */
final class AllowedClassesResolver
{
    public const WILDCARD = '*';

    /**
     * 解析 allowed_classes 值.
     *
     * @param bool|list<string> $allowedClasses 用户配置：false / true / 类名列表
     *                                          （元素为精确类名，或以 "*" 结尾的通配命名空间前缀，两者可混用）
     * @param string            $payload        待 unserialize 的序列化字符串
     *
     * @return bool|list<string> 可直接传给 unserialize 的 allowed_classes 值：
     *                           false / true 与纯精确类名列表原样返回（不做 payload 扫描，
     *                           行为与现状完全一致）；仅当列表含通配条目时才展开为
     *                           「精确条目 + 通配命中的具体类名」列表
     *
     * @throws \InvalidArgumentException 配置非法（空条目 / 裸 "*"）
     */
    public static function resolve(string $payload, bool|array $allowedClasses): bool|array
    {
        if (!is_array($allowedClasses)) {
            return $allowedClasses;
        }
        // 配置校验对所有数组输入生效：空串 / 裸 "*" 等非法条目尽早暴露
        // （合法输入不受影响，仍按各自的路径原样处理）
        self::assertValidEntries($allowedClasses);
        if (!self::hasWildcard($allowedClasses)) {
            return $allowedClasses;
        }

        $prefixes = [];
        $allowed = [];
        foreach ($allowedClasses as $entry) {
            if (str_ends_with($entry, self::WILDCARD)) {
                // 只剥一个 "*"（"**" 退化为无效前缀而非匹配一切的前缀）；
                // 允许前导 "\"（完全限定名写法）。"Foo\*" 的前缀 "Foo\"
                // 天然落在命名空间边界：Foo\Bar、Foo\Sub\Baz 命中，
                // FooBar 不以 "Foo\" 开头不命中
                $prefix = substr($entry, 0, -1);
                if (str_starts_with($prefix, '\\')) {
                    $prefix = substr($prefix, 1);
                }
                // 与 PHP 白名单对精确类名的比较一致：ASCII 大小写不敏感
                $prefixes[] = strtolower($prefix);
            } else {
                $allowed[] = $entry;
            }
        }

        foreach (self::extractClassNames($payload) as $candidate) {
            $lowerCased = strtolower($candidate);
            foreach ($prefixes as $prefix) {
                if (str_starts_with($lowerCased, $prefix)) {
                    if (!in_array($candidate, $allowed, true)) {
                        $allowed[] = $candidate;
                    }
                    break;
                }
            }
        }

        return $allowed;
    }

    /**
     * 白名单里是否含通配条目（决定读取时是否需要扫描 payload）.
     *
     * @param list<string> $allowedClasses
     */
    public static function hasWildcard(array $allowedClasses): bool
    {
        foreach ($allowedClasses as $entry) {
            if (is_string($entry) && '' !== $entry && str_ends_with($entry, self::WILDCARD)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 校验白名单条目，配置错误尽早失败（驱动 setOptions 装配期调用）.
     *
     * 非字符串 / 空串条目同样拒绝：空串作为前缀会匹配一切类名，
     * 等于无声放开整个白名单.
     *
     * @param list<mixed> $entries
     *
     * @throws \InvalidArgumentException
     */
    public static function assertValidEntries(array $entries): void
    {
        foreach ($entries as $entry) {
            self::assertValidEntry($entry);
        }
    }

    private static function assertValidEntry(mixed $entry): void
    {
        if (!is_string($entry) || '' === $entry) {
            throw new \InvalidArgumentException(sprintf('allowed_classes entries must be non-empty class name strings, got %s', get_debug_type($entry)));
        }
        if (self::WILDCARD === $entry) {
            throw new \InvalidArgumentException('allowed_classes entry "*" matches every class; use allowed_classes=true to express that explicitly');
        }
    }

    /**
     * 从 payload 提取候选类名.
     *
     * 覆盖两类形态：
     * 1. O:<len>:"<class>" / C:<len>:"<class>"：unserialize 实例化对象的唯一
     *    入口。serialize 的字符串内容不做转义（长度是唯一定界依据），必须
     *    按长度截取并校验收尾引号——仅靠引号定界的宽松正则会把内容里的
     *    引号误当作类名边界；
     * 2. 私有属性名的 \0Class\0prop 形态：属性名的类名部分不会被实例化，
     *    多列为无害候选——覆盖它只为「畸形/未覆盖形态宁可多允许」.
     *
     * @return list<string>
     */
    private static function extractClassNames(string $payload): array
    {
        $candidates = [];
        if (preg_match_all('/[OC]:(-?\d+):"/', $payload, $matches, PREG_OFFSET_CAPTURE)) {
            $payloadLength = strlen($payload);
            foreach ($matches[1] as [$lengthText, $offset]) {
                // 长度数字之后是 ':"'，跳过即类名起点；按长度截取并校验
                // 以 '"' 收尾。校验不过的畸形部分跳过：unserialize 自身
                // 也解析不了它，不存在实例化风险
                $length = (int) $lengthText;
                $start = $offset + strlen($lengthText) + 2;
                if ($length <= 0 || $start + $length >= $payloadLength) {
                    continue;
                }
                if ('"' === $payload[$start + $length]) {
                    $candidates[] = substr($payload, $start, $length);
                }
            }
        }
        if (preg_match_all("/\x00([A-Za-z_\x80-\xff\\\\][A-Za-z0-9_\x80-\xff\\\\]*)\x00/", $payload, $matches)) {
            foreach ($matches[1] as $name) {
                $candidates[] = $name;
            }
        }

        return array_values(array_unique($candidates));
    }
}
