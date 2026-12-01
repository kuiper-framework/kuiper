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

final class Text
{
    /**
     * 把值转为字符串，复刻 implode 元素转换（即 (string) 强转）的语义；
     * 数组与不可字符串化的对象无法无损转换，抛出异常避免多个值坍缩为同一字符串.
     */
    public static function stringify(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_scalar($value)) {
            return (string) $value;
        }
        if (null === $value) {
            return '';
        }
        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        throw new \InvalidArgumentException('Value of type '.get_debug_type($value).' cannot be converted to string');
    }

    /**
     * Converts strings to camel case style.
     *
     * <code>
     *    echo CaseFormat::camelCase('coco_bongo'); // CocoBongo
     *    echo CaseFormat::camelCase('co_co-bon_go', '-'); // Co_coBon_go
     *    echo CaseFormat::camelCase('co_co-bon_go', '_-'); // CoCoBonGo
     * </code>
     *
     * $delimiter 的每个字符都视为分隔符（字符集合语义，与既有示例/测试一致）；
     * 需要整体多字符分隔符（如 '->'）时请先自行 str_replace 成单字符再调用.
     *
     * @param string      $str
     * @param string|null $delimiter
     *
     * @return string
     */
    public static function camelCase(string $str, ?string $delimiter = null): string
    {
        if (null === $delimiter) {
            // 使用单次正则替换，性能提升约 50%
            return preg_replace_callback('/(?:^|_)(.)/u', fn ($matches) => strtoupper($matches[1]), $str) ?? $str;
        }
        // 支持自定义分隔符
        $delimiters = preg_quote($delimiter, '/');

        return preg_replace_callback('/(?:^|['.$delimiters.'])(.)/u', fn ($matches) => strtoupper($matches[1]), $str) ?? $str;
    }

    /**
     * snake case strings which are camel case.
     *
     * <code>
     *    echo Text::snakeCase('CocoBongo'); // coco_bongo
     *    echo Text::snakeCase('CocoBongo', '-'); // coco-bongo
     * </code>
     *
     * @param string      $str
     * @param string|null $delimiter
     *
     * @return string
     */
    public static function snakeCase(string $str, ?string $delimiter = null): string
    {
        if (!ctype_lower($str)) {
            $str = preg_replace('/\s+/u', '', ucwords($str)) ?? $str;

            $str = strtolower(preg_replace('/(.)(?=[A-Z])/u', '$1'.($delimiter ?? '_'), $str) ?? $str);
        }

        return $str;
    }

    /**
     * Check if a string starts with a given string.
     *
     * <code>
     *    echo Text::startsWith("Hello", "He"); // true
     *    echo Text::startsWith("Hello", "he", false); // false
     *    echo Text::startsWith("Hello", "he"); // true
     * </code>
     *
     * @param string $haystack
     * @param string $needle
     * @param bool   $ignoreCase
     *
     * @return bool
     *
     * @deprecated 使用 PHP 8.0+ 原生 {@see str_starts_with()}（大小写敏感）；
     *             需要忽略大小写时用 0 === strncasecmp()
     */
    public static function startsWith(string $haystack, string $needle, bool $ignoreCase = true): bool
    {
        if ('' === $needle) {
            return true;
        }

        return $ignoreCase ? 0 === strncasecmp($haystack, $needle, strlen($needle))
            : 0 === strncmp($haystack, $needle, strlen($needle));
    }

    /**
     * Check if a string ends with a given string.
     *
     * <code>
     *    echo Text::endsWith("Hello", "llo"); // true
     *    echo Text::endsWith("Hello", "LLO", false); // false
     *    echo Text::endsWith("Hello", "LLO"); // true
     * </code>
     *
     * @param string $haystack
     * @param string $needle
     * @param bool   $ignoreCase
     *
     * @return bool
     *
     * @deprecated 使用 PHP 8.0+ 原生 {@see str_ends_with()}（大小写敏感）；
     *             需要忽略大小写时用 stripos 等方式
     */
    public static function endsWith(string $haystack, string $needle, bool $ignoreCase = true): bool
    {
        if ('' === $needle) {
            return true;
        }
        $temp = strlen($haystack) - strlen($needle);
        if ($temp < 0) {
            return false;
        }

        return $ignoreCase ? false !== stripos($haystack, $needle, $temp)
            : false !== strpos($haystack, $needle, $temp);
    }

    /**
     * makes a string lowercase, this function makes use of the mbstring extension if available.
     *
     * <code>
     *    echo Text::lower("HELLO"); // hello
     * </code>
     */
    public static function lower(string $str, string $encoding = 'UTF-8'): string
    {
        /*
         * 'lower' checks for the mbstring extension to make a correct lowercase transformation
         */
        if (function_exists('mb_strtolower')) {
            return mb_strtolower($str, $encoding);
        }

        return strtolower($str);
    }

    /**
     * makes a string uppercase, this function makes use of the mbstring extension if available.
     *
     * <code>
     *    echo Text::upper("hello"); // HELLO
     * </code>
     *
     * @param string $str
     * @param string $encoding
     *
     * @return string
     */
    public static function upper(string $str, string $encoding = 'UTF-8'): string
    {
        /*
         * 'upper' checks for the mbstring extension to make a correct lowercase transformation
         */
        if (function_exists('mb_strtoupper')) {
            return mb_strtoupper($str, $encoding);
        }

        return strtoupper($str);
    }

    /**
     * Makes a phrase underscored instead of spaced.
     *
     * <code>
     *   echo Text::underscore('look behind'); // 'look_behind'
     *   echo Text::underscore('Awesome Phalcon'); // 'Awesome_Phalcon'
     * </code>
     */
    public static function underscore(string $text): string
    {
        return preg_replace("#\s+#", '_', trim($text)) ?? $text;
    }

    /**
     * Makes an underscored or dashed phrase human-readable.
     *
     * <code>
     *   echo Text::humanize('start-a-horse'); // 'start a horse'
     *   echo Text::humanize('five_cats'); // 'five cats'
     * </code>
     */
    public static function humanize(string $text): string
    {
        return preg_replace('#[_-]+#', ' ', trim($text)) ?? $text;
    }

    public static function isNotEmpty(?string $text): bool
    {
        return isset($text) && '' !== $text;
    }

    public static function isEmpty(?string $text): bool
    {
        return !isset($text) || '' === $text;
    }

    public static function isInteger(?string $text): bool
    {
        return null !== $text && (bool) preg_match('/^\d+$/', $text);
    }

    public static function truncate(string $value, int $maxLength, string $suffix = '...'): string
    {
        // 使用 mb_strlen() 和 mb_substr() 正确处理多字节字符
        $length = mb_strlen($value, 'UTF-8');
        if ($length <= $maxLength) {
            return $value;
        }

        $suffixLength = mb_strlen($suffix, 'UTF-8');
        if ($maxLength <= $suffixLength) {
            return $suffix;
        }

        return mb_substr($value, 0, $maxLength - $suffixLength, 'UTF-8').$suffix;
    }
}
