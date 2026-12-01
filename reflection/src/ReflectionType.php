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

namespace kuiper\reflection;

use kuiper\reflection\parser\PhpstanTypeParser;
use kuiper\reflection\type\CompositeType;

abstract class ReflectionType implements ReflectionTypeInterface
{
    private static ?TypeParserInterface $PARSER = null;

    private static ?TypeFilterRegistryInterface $filterRegistry = null;

    public function __construct(private bool $allowsNull = false)
    {
    }

    public function withAllowsNull(bool $allowsNull): ReflectionTypeInterface
    {
        if ($this->allowsNull === $allowsNull) {
            return $this;
        }
        $type = clone $this;
        $type->allowsNull = $allowsNull;

        return $type;
    }

    public function allowsNull(): bool
    {
        return $this->allowsNull;
    }

    public static function fromPhpType(?\ReflectionType $type): ReflectionTypeInterface
    {
        if (null === $type) {
            return self::parse('mixed');
        }
        if ($type instanceof \ReflectionNamedType) {
            return self::parse(($type->allowsNull() ? '?' : '').$type->getName());
        }

        if ($type instanceof \ReflectionUnionType) {
            return new CompositeType(array_map(static function (\ReflectionType $subType) {
                return self::fromPhpType($subType);
            }, $type->getTypes()));
        }

        return self::parse((string) $type);
    }

    public static function phpTypeAsString(\ReflectionType $type): string
    {
        return (string) $type;
    }

    public static function parse(string $typeString): ReflectionTypeInterface
    {
        $typeString = trim($typeString);
        if ('' === $typeString) {
            throw new \InvalidArgumentException('Type string cannot be empty');
        }

        return self::getParser()->parse($typeString);
    }

    public static function getParser(): TypeParserInterface
    {
        if (null === self::$PARSER) {
            self::$PARSER = new PhpstanTypeParser();
        }

        return self::$PARSER;
    }

    /**
     * @internal 仅供测试或顶层装配修改全局解析器；业务代码应通过
     *           ReflectionConfiguration 装配 parser（全局静态状态会污染进程）
     */
    public static function setParser(TypeParserInterface $parser): void
    {
        self::$PARSER = $parser;
    }

    /**
     * Sets the type filter registry.
     *
     * Allows custom type and filter mapping relationships
     *
     * @internal 仅供测试或顶层装配修改全局过滤器注册表
     */
    public static function setFilterRegistry(TypeFilterRegistryInterface $registry): void
    {
        self::$filterRegistry = $registry;
    }

    /**
     * Gets the type filter registry.
     *
     * Returns the default registry instance if not set
     */
    public static function getFilterRegistry(): TypeFilterRegistryInterface
    {
        if (null === self::$filterRegistry) {
            self::$filterRegistry = new DefaultTypeFilterRegistry();
        }

        return self::$filterRegistry;
    }

    /**
     * Describes type of value.
     *
     * @param mixed $value
     *
     * @return string
     */
    public static function describe(mixed $value): string
    {
        return get_debug_type($value);
    }

    /**
     * checks whether the value is valid.
     *
     * @param mixed $value
     */
    public function isValid(mixed $value): bool
    {
        if (null === $value && $this->allowsNull()) {
            return true;
        }
        $filter = self::createFilter($this);
        if (null !== $filter) {
            return $filter->isValid($value);
        }

        return true;
    }

    /**
     * Sanitizes input value.
     *
     * @param mixed $value
     *
     * @return mixed
     */
    public function sanitize(mixed $value): mixed
    {
        if (null === $value && $this->allowsNull()) {
            return null;
        }
        $filter = self::createFilter($this);

        return null !== $filter ? $filter->sanitize($value) : $value;
    }

    /**
     * @return TypeFilterInterface
     *
     * @SuppressWarnings(PHPMD)
     */
    private static function createFilter(ReflectionTypeInterface $type): ?TypeFilterInterface
    {
        return self::getFilterRegistry()->getFilter($type);
    }

    protected function getDisplayString(): string
    {
        return $this->getName();
    }

    public function __toString(): string
    {
        return ($this->allowsNull() ? '?' : '').$this->getDisplayString();
    }

    public function isArray(): bool
    {
        return false;
    }

    public function isPrimitive(): bool
    {
        return false;
    }

    public function isScalar(): bool
    {
        return false;
    }

    public function isCompound(): bool
    {
        return false;
    }

    public function isPseudo(): bool
    {
        return false;
    }

    public function isNull(): bool
    {
        return false;
    }

    public function isResource(): bool
    {
        return false;
    }

    public function isClass(): bool
    {
        return false;
    }

    public function isObject(): bool
    {
        return false;
    }

    public function isComposite(): bool
    {
        return false;
    }

    public function isUnknown(): bool
    {
        return false;
    }

    public function equals(ReflectionTypeInterface $other): bool
    {
        return get_class($other) === get_class($this)
            && $this->getName() === $other->getName()
            && $this->allowsNull() === $other->allowsNull();
    }
}
