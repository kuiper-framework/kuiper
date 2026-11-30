<?php

declare(strict_types=1);

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace kuiper\web\view;

/**
 * 视图辅助函数类.
 *
 * 提供安全的 HTML 输出辅助方法，防止 XSS 攻击
 */
final class ViewHelpers
{
    /**
     * 转义 HTML 输出.
     *
     * @param \Stringable|string|int|float|bool|null $value 要转义的值
     */
    public static function e(\Stringable|string|int|float|bool|null $value): string
    {
        if (null === $value) {
            return '';
        }

        return htmlspecialchars(
            (string) $value,
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        );
    }

    /**
     * 原始输出（不转义）.
     *
     * @param \Stringable|string|int|float|bool|null $value 要输出的值
     */
    public static function raw(\Stringable|string|int|float|bool|null $value): string
    {
        if (null === $value) {
            return '';
        }

        return (string) $value;
    }

    /**
     * 转义 JavaScript 字符串.
     *
     * @param \Stringable|string|int|float|bool|null $value 要转义的值
     */
    public static function js(\Stringable|string|int|float|bool|null $value): string
    {
        if (null === $value) {
            return '';
        }

        return addcslashes((string) $value, "\\'\"\r\n\t<>");
    }

    /**
     * 转义 URL 参数.
     *
     * @param \Stringable|string|int|float|bool|null $value 要转义的值
     */
    public static function url(\Stringable|string|int|float|bool|null $value): string
    {
        if (null === $value) {
            return '';
        }

        return rawurlencode((string) $value);
    }

    /**
     * 生成 CSRF token 隐藏字段.
     */
    public static function csrfField(string $token): string
    {
        return sprintf(
            '<input type="hidden" name="_token" value="%s">',
            self::e($token)
        );
    }

    /**
     * 生成方法隐藏字段.
     */
    public static function methodField(string $method): string
    {
        return sprintf(
            '<input type="hidden" name="_method" value="%s">',
            self::e($method)
        );
    }
}
