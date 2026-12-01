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

class StringTypeFilter implements StatelessTypeFilterInterface
{
    public function isValid(mixed $value): bool
    {
        return is_string($value);
    }

    public function sanitize(mixed $value): string
    {
        if (is_scalar($value)) {
            return (string) $value;
        }
        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        return '';
    }
}
