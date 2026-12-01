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

namespace kuiper\reflection\filter;

use kuiper\reflection\StatelessTypeFilterInterface;

class IntegerTypeFilter implements StatelessTypeFilterInterface
{
    public function isValid(mixed $value): bool
    {
        return false !== filter_var($value, FILTER_VALIDATE_INT);
    }

    public function sanitize(mixed $value): int
    {
        // 与 PHP 的 (int) 强制转换语义保持一致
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

        return 0;
    }
}
