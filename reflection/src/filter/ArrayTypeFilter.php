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

use kuiper\reflection\ReflectionTypeInterface;
use kuiper\reflection\type\ArrayType;
use kuiper\reflection\TypeFilterInterface;

class ArrayTypeFilter implements TypeFilterInterface
{
    private const MAX_RECURSION_DEPTH = 100;
    private const SINGLE_DIMENSION = 1;

    public function __construct(private readonly ArrayType $type)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function isValid(mixed $value): bool
    {
        $dimension = $this->type->getDimension();
        if ($dimension > self::MAX_RECURSION_DEPTH) {
            throw new \InvalidArgumentException(sprintf('Array dimension %d exceeds maximum allowed depth %d', $dimension, self::MAX_RECURSION_DEPTH));
        }

        return $this->validateArray($value, $this->type->getValueType(), $dimension);
    }

    /**
     * {@inheritDoc}
     *
     * @return array<mixed>
     */
    public function sanitize(mixed $value): array
    {
        if (null === $value) {
            return [];
        }

        if (!is_array($value)) {
            throw new \InvalidArgumentException(sprintf('Expected array, got %s', get_debug_type($value)));
        }

        return $this->sanitizeArray($value, $this->type->getValueType(), $this->type->getDimension());
    }

    private function validateArray(mixed $value, ReflectionTypeInterface $valueType, int $dimension): bool
    {
        if (!is_array($value)) {
            return false;
        }
        if (self::SINGLE_DIMENSION === $dimension) {
            foreach ($value as $item) {
                if (!$valueType->isValid($item)) {
                    return false;
                }
            }
        } else {
            foreach ($value as $item) {
                if (!$this->validateArray($item, $valueType, $dimension - 1)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @return array<mixed>
     */
    private function sanitizeArray(mixed $value, ReflectionTypeInterface $valueType, int $dimension): array
    {
        if (!is_array($value)) {
            throw new \InvalidArgumentException(sprintf('Expected array, got %s', get_debug_type($value)));
        }

        $result = [];
        if (self::SINGLE_DIMENSION === $dimension) {
            foreach ($value as $key => $item) {
                $result[$key] = $valueType->sanitize($item);
            }
        } else {
            foreach ($value as $key => $item) {
                $result[$key] = $this->sanitizeArray($item, $valueType, $dimension - 1);
            }
        }

        return $result;
    }
}
