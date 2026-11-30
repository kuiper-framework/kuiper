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
 * 读取环境变量.
 *
 * 取值顺序: $_ENV → $_SERVER → getenv().
 * php-fpm / php -S 等非 CLI SAPI 的 variables_order 默认不含 E,
 * 环境变量只在 getenv() 可见, 超全局数组里没有 — 最后回落 getenv().
 *
 * 未设置时返回 $default 并保留其原始类型 (false 仍是 bool, 0 仍是 int),
 * 已设置时返回字符串值.
 *
 * 返回类型的条件分支只为让 PHPStan 在调用点保持既有推断:
 * 字符串/null 默认值仍推断为 ?string (与改动前一致), 标量默认值则带上其自身类型.
 *
 * @template TDefault of bool|int|float|string|null
 *
 * @param string   $name    环境变量名
 * @param TDefault $default 未设置时的默认值
 *
 * @return (TDefault is bool ? (string|bool) : (TDefault is int ? (string|int) : (TDefault is float ? (string|float) : (string|null))))
 */
function env(string $name, bool|int|float|string|null $default = null): string|bool|int|float|null
{
    $value = $_ENV[$name] ?? $_SERVER[$name] ?? null;
    if (null === $value) {
        // getenv() 缺失时返回 false — 不能与 "0" 这类合法取值混为一谈
        $value = getenv($name);
        if (false === $value) {
            return $default;
        }
    }

    if (!is_scalar($value)) {
        return $default;
    }

    return (string) $value;
}

/**
 * 以布尔语义读取环境变量.
 *
 * 未设置时返回 $default; 已设置时按下列字面量解析 (大小写不敏感, 忽略首尾空白):
 * - 真: 1 / true / on / yes
 * - 假: 0 / false / off / no / 空字符串
 * 其余取值视为配置错误并抛出异常, 避免 "false"、"off" 这类字符串被当成真.
 *
 * @param string $name    环境变量名
 * @param bool   $default 未设置时的默认值
 *
 * @throws \InvalidArgumentException 环境变量的值不是合法的布尔字面量
 */
function env_bool(string $name, bool $default = false): bool
{
    // 默认值取 null — 返回 null 表示环境变量未设置, 与设置为空字符串区分开
    $value = env($name);
    if (null === $value) {
        return $default;
    }

    return match (strtolower(trim($value))) {
        '1', 'true', 'on', 'yes' => true,
        '0', 'false', 'off', 'no', '' => false,
        default => throw new \InvalidArgumentException(sprintf('环境变量 %s 的值 "%s" 不是合法的布尔值', $name, $value)),
    };
}

function describe_error(\Throwable $error): string
{
    return sprintf('%s: %s in %s:%d', get_class($error), $error->getMessage(), $error->getFile(), $error->getLine());
}
