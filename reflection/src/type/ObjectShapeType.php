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

/**
 * 对象形状类型.
 *
 * 表示具有已知属性的对象，例如: object{name: string, age: int}
 */
class ObjectShapeType extends ReflectionType
{
    /**
     * @param array<string, ReflectionTypeInterface> $properties         属性映射
     * @param array<string, bool>                    $optionalProperties 可选属性映射
     */
    public function __construct(
        private readonly array $properties,
        private readonly array $optionalProperties = [],
        bool $allowsNull = false,
    ) {
        parent::__construct($allowsNull);
    }

    /**
     * 获取所有属性.
     *
     * @return array<string, ReflectionTypeInterface>
     */
    public function getProperties(): array
    {
        return $this->properties;
    }

    /**
     * 获取指定属性类型.
     *
     * @param string $name 属性名
     *
     * @return ReflectionTypeInterface|null
     */
    public function getProperty(string $name): ?ReflectionTypeInterface
    {
        return $this->properties[$name] ?? null;
    }

    /**
     * 检查属性是否存在.
     */
    public function hasProperty(string $name): bool
    {
        return isset($this->properties[$name]);
    }

    /**
     * 检查属性是否可选.
     */
    public function isPropertyOptional(string $name): bool
    {
        return $this->optionalProperties[$name] ?? false;
    }

    public function getName(): string
    {
        $properties = [];
        foreach ($this->properties as $key => $type) {
            $optional = $this->isPropertyOptional($key) ? '?' : '';
            $properties[] = $key.$optional.': '.$type->getName();
        }

        return 'object{'.implode(', ', $properties).'}';
    }

    protected function getDisplayString(): string
    {
        return $this->getName();
    }

    public function isObject(): bool
    {
        return true;
    }

    public function isCompound(): bool
    {
        return true;
    }

    public function isValid(mixed $value): bool
    {
        if (null === $value && $this->allowsNull()) {
            return true;
        }

        if (!is_object($value)) {
            return false;
        }

        // 检查所有必需属性
        foreach ($this->properties as $key => $type) {
            if ($this->isPropertyOptional($key) && !property_exists($value, $key)) {
                continue;
            }
            if (!property_exists($value, $key)) {
                return false;
            }
            $propValue = $value->{$key};
            if (!$type->isValid($propValue)) {
                return false;
            }
        }

        return true;
    }

    public function equals(ReflectionTypeInterface $other): bool
    {
        if (!parent::equals($other)) {
            return false;
        }

        if (!$other instanceof self) {
            return false;
        }

        if (count($this->properties) !== count($other->properties)) {
            return false;
        }

        foreach ($this->properties as $key => $type) {
            if (!$other->hasProperty($key)) {
                return false;
            }
            if ($this->isPropertyOptional($key) !== $other->isPropertyOptional($key)) {
                return false;
            }
            $otherType = $other->getProperty($key);
            if (!$otherType instanceof ReflectionTypeInterface || !$type->equals($otherType)) {
                return false;
            }
        }

        return true;
    }
}
