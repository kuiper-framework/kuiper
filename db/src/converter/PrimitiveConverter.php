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

namespace kuiper\db\converter;

use kuiper\db\metadata\ColumnInterface;
use kuiper\reflection\ReflectionType;
use kuiper\reflection\ReflectionTypeInterface;

class PrimitiveConverter implements AttributeConverterInterface
{
    /**
     * @param ReflectionTypeInterface|null $type null 表示按列类型解析（类名键注册时用），
     *                                           此时转换行为与「按类型名键注册」的实例一致
     */
    public function __construct(private readonly ?ReflectionTypeInterface $type = null)
    {
    }

    /**
     * 解析本次转换使用的类型：显式指定优先，否则取列（属性）自身的类型.
     */
    private function resolveType(ColumnInterface $column): ReflectionTypeInterface
    {
        return $this->type ?? $column->getType();
    }

    /**
     * {@inheritdoc}
     */
    public function convertToDatabaseColumn(mixed $attribute, ColumnInterface $column): mixed
    {
        // 只挡非标量会让 int 列收到 'abc' 原样写库，与读路径的 sanitize 强转不对称
        $type = $this->resolveType($column);
        if (null !== $attribute && !$type->isValid($attribute)) {
            throw new \InvalidArgumentException(sprintf('Cannot convert %s to %s', ReflectionType::describe($attribute), $type->getName()));
        }

        return $attribute;
    }

    /**
     * {@inheritdoc}
     */
    public function convertToEntityAttribute(mixed $dbData, ColumnInterface $column): mixed
    {
        return $this->resolveType($column)->sanitize($dbData);
    }
}
