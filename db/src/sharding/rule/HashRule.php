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

namespace kuiper\db\sharding\rule;

class HashRule extends AbstractRule
{
    public function __construct(string $field, private readonly int $bucket)
    {
        parent::__construct($field);
        // bucket = 0 会在查询期抛 DivisionByZeroError
        if ($bucket < 1) {
            throw new \InvalidArgumentException(sprintf('Bucket must be a positive integer, got %d', $bucket));
        }
    }

    public function getBucket(): int
    {
        return $this->bucket;
    }

    protected function getPartitionFor(mixed $value): string|int
    {
        if (!\is_numeric($value) || $value != (int) $value) {
            throw new \InvalidArgumentException("Value of column '{$this->getField()}' must be an integer, Got ".get_debug_type($value));
        }

        // PHP 的 % 保留被除数符号（-5 % 4 === -1），取绝对值保证分区编号非负
        return abs((int) $value) % $this->bucket;
    }
}
