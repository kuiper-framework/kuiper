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

abstract class AbstractRule implements FieldAwareRuleInterface
{
    public function __construct(private readonly string $field)
    {
    }

    public function getField(): string
    {
        return $this->field;
    }

    /**
     * Gets the sharding partition by value.
     */
    abstract protected function getPartitionFor(mixed $value): int|string;

    /**
     * {@inheritDoc}
     *
     * @param array<mixed> $fields
     */
    public function getPartition(array $fields): int|string
    {
        if (!array_key_exists($this->field, $fields)) {
            throw new \InvalidArgumentException(sprintf('Sharding field "%s" is missing', $this->field));
        }
        $value = $fields[$this->field];
        if (!is_int($value) && !is_string($value)) {
            throw new \InvalidArgumentException(sprintf('Sharding field "%s" must be int or string, %s given', $this->field, get_debug_type($value)));
        }

        return $this->getPartitionFor($value);
    }
}
