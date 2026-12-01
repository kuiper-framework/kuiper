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

class CompositeType extends ReflectionType
{
    /**
     * @param ReflectionTypeInterface[] $types
     */
    public function __construct(private readonly array $types)
    {
        // 允许 null 的成员（含 NullType 与 ?T）决定联合类型的可空性；
        // allowsNull()/__toString() 直接复用基类实现，避免覆盖后与
        // withAllowsNull() 的可空状态脱节（LSP）
        $allowsNull = false;
        foreach ($this->types as $type) {
            if ($type instanceof NullType || $type->allowsNull()) {
                $allowsNull = true;
                break;
            }
        }
        parent::__construct($allowsNull);
    }

    /**
     * @param array<int, ReflectionTypeInterface> $types
     */
    public static function create(array $types): ReflectionTypeInterface
    {
        // Remove duplicate types
        $uniqueTypes = [];
        $seen = [];
        foreach ($types as $type) {
            $key = $type->getName();
            if (!isset($seen[$key])) {
                $uniqueTypes[] = $type;
                $seen[$key] = true;
            }
        }
        $types = $uniqueTypes;

        if (1 === count($types)) {
            return $types[0];
        }
        if (2 === count($types)) {
            if ($types[0] instanceof NullType) {
                return $types[1]->withAllowsNull(true);
            }
            if ($types[1] instanceof NullType) {
                return $types[0]->withAllowsNull(true);
            }
        }

        return new self($types);
    }

    /**
     * @return ReflectionTypeInterface[]
     */
    public function getTypes(): array
    {
        return $this->types;
    }

    public function getName(): string
    {
        return implode('|', array_map(static function (ReflectionTypeInterface $type): string {
            return $type->getName();
        }, $this->types));
    }

    /**
     * 成员按各自的字符串化（含自身可空标记）拼接——不能走基类默认的
     * getName() 拼接，否则 ArrayType 成员会显示成 mixed[] 而非 array；
     * 联合类型自身的可空 '?' 由基类 __toString() 统一加前缀.
     */
    protected function getDisplayString(): string
    {
        return implode('|', array_map(static function (ReflectionTypeInterface $type): string {
            return (string) $type;
        }, $this->types));
    }

    public function isComposite(): bool
    {
        return true;
    }
}
