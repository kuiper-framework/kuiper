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

namespace kuiper\serializer\adapter\valinor;

/**
 * Enum Converter for Valinor Mapper.
 *
 * Transforms string values back to UnitEnum instances.
 *
 * Note: Valinor converters use the return type to determine which types they handle.
 * This converter returns UnitEnum, so it will be invoked for string-to-enum conversions.
 * The $next callable handles the actual conversion using Valinor's built-in enum support.
 */
class EnumConverter
{
    /**
     * @param \UnitEnum|string $value
     *
     * @return \UnitEnum|string
     */
    public function __invoke(mixed $value, callable $next): mixed
    {
        // 如果已经是枚举，直接返回
        if ($value instanceof \UnitEnum) {
            return $value;
        }

        // 字符串让 Valinor 默认处理
        if (is_string($value)) {
            return $next($value);
        }

        return $next($value);
    }
}
