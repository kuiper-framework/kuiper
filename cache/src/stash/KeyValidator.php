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
 * 缓存键合法性校验（PSR-6 / PSR-16）.
 *
 * 池层与所有驱动共用同一套规则：键必须至少包含一个非空分段。
 * 分段以 "/" 分隔，这与 RedisDriver 的键名映射规则一致——
 * 空键、"/"、"//" 这类没有任何有效分段的键会被所有驱动 md5/sha256
 * 成同一个存储键互相覆盖，因此统一拒绝。
 *
 * @throws InvalidArgumentException 由 {@see KeyValidator::assertValid()} 抛出
 */
final class KeyValidator
{
    /**
     * 键是否合法：至少包含一个非空分段.
     */
    public static function isValid(string $key): bool
    {
        return [] !== self::segments($key);
    }

    /**
     * 校验键合法性，非法时抛出异常.
     *
     * 异常同时实现 Psr\Cache\InvalidArgumentException 与
     * Psr\SimpleCache\InvalidArgumentException，池层（PSR-6）与
     * SimpleCache 适配层（PSR-16）都按各自规范要求抛出它.
     *
     * @throws InvalidArgumentException 键为空或不含任何有效分段时抛出
     */
    public static function assertValid(string $key): void
    {
        if (!self::isValid($key)) {
            throw new InvalidArgumentException(sprintf('Cache key "%s" is invalid: the key must contain at least one non-empty segment.', $key));
        }
    }

    /**
     * 规范化单个 PSR-16 键：必须是非空字符串，且包含至少一个有效分段.
     *
     * PSR-16 的键是 string；此前 ArrayCache/SimpleCache 接受 int、
     * ChainedCache/SwooleTableCache 拒绝 int 且错误文案不一致，
     * 统一收敛到本方法。
     *
     * @throws InvalidArgumentException 键类型不支持或不含任何有效分段时抛出
     */
    public static function normalize(mixed $key): string
    {
        if (!\is_string($key)) {
            throw new InvalidArgumentException(sprintf('Cache key must be a non-empty string, "%s" given.', get_debug_type($key)));
        }
        self::assertValid($key);

        return $key;
    }

    /**
     * 校验一组 PSR-16 键，全部合法时返回字符串键列表.
     *
     * @param iterable<mixed> $keys
     *
     * @return array<int, string>
     *
     * @throws InvalidArgumentException 任一键类型不支持或不含任何有效分段时抛出
     */
    public static function normalizeKeys(iterable $keys): array
    {
        $normalized = [];
        foreach ($keys as $key) {
            $normalized[] = self::normalize($key);
        }

        return $normalized;
    }

    /**
     * 按 "/" 拆分出键的有效分段（跳过空分段）.
     *
     * @return array<int, string>
     */
    public static function segments(string $key): array
    {
        return array_values(array_filter(
            explode('/', $key),
            static fn (string $segment): bool => '' !== $segment
        ));
    }
}
