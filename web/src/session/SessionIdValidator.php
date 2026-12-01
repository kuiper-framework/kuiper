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

namespace kuiper\web\session;

/**
 * 会话 ID 格式校验的唯一来源.
 *
 * 长度区间兼容 PHP 原生 session.sid_length 的常见取值（PHP 8.4 前后默认
 * 26 与 32），字符集与各类 session handler 保持一致。
 */
final class SessionIdValidator
{
    public const MIN_LENGTH = 22;
    public const MAX_LENGTH = 256;

    private const PATTERN = '/^[0-9A-Za-z,_-]+$/';

    private function __construct()
    {
    }

    public static function isValid(string $sessionId): bool
    {
        $length = strlen($sessionId);

        return $length >= self::MIN_LENGTH
            && $length <= self::MAX_LENGTH
            && 1 === preg_match(self::PATTERN, $sessionId);
    }
}
