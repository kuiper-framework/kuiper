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

namespace kuiper\reflection\type;

use kuiper\reflection\ReflectionType;
use kuiper\reflection\ReflectionTypeInterface;

class ArrayType extends ReflectionType
{
    private const DEFAULT_DIMENSION = 1;

    public function __construct(
        private readonly ReflectionTypeInterface $valueType,
        private readonly int $dimension = self::DEFAULT_DIMENSION,
        bool $allowsNull = false,
    ) {
        parent::__construct($allowsNull);
    }

    public static function create(ReflectionTypeInterface $valueType, bool $allowsNull = false, int $dimension = self::DEFAULT_DIMENSION): self
    {
        if ($valueType instanceof self) {
            return self::create($valueType->valueType, $allowsNull, $dimension + $valueType->dimension);
        }

        return new self($valueType, $dimension, $allowsNull);
    }

    public function getValueType(): ReflectionTypeInterface
    {
        return $this->valueType;
    }

    public function getDimension(): int
    {
        return $this->dimension;
    }

    public function getName(): string
    {
        return $this->valueType->getName().str_repeat('[]', $this->dimension);
    }

    protected function getDisplayString(): string
    {
        return self::DEFAULT_DIMENSION === $this->dimension && $this->valueType instanceof MixedType ? 'array' : $this->getName();
    }

    public function isArray(): bool
    {
        return true;
    }

    public function isCompound(): bool
    {
        return $this->isUnknown();
    }

    public function isUnknown(): bool
    {
        return $this->valueType instanceof MixedType;
    }

    public function isPrimitive(): bool
    {
        return $this->isCompound();
    }

    public function equals(ReflectionTypeInterface $other): bool
    {
        return $other instanceof self
            && $this->allowsNull() === $other->allowsNull()
            && $this->getDimension() === $other->getDimension()
            && $this->getValueType()->equals($other->getValueType());
    }
}
