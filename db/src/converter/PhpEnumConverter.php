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
use kuiper\helper\EnumHelper;

class PhpEnumConverter implements AttributeConverterInterface
{
    public function __construct()
    {
    }

    /**
     * {@inheritdoc}
     */
    public function convertToDatabaseColumn(mixed $attribute, ColumnInterface $column): mixed
    {
        if ($attribute instanceof \BackedEnum) {
            return $attribute->value;
        }

        if ($attribute instanceof \UnitEnum) {
            return $attribute->name;
        }

        $attributeText = is_scalar($attribute) ? (string) $attribute : get_debug_type($attribute);
        $enumType = $column->getType()->getName();
        if (is_a($enumType, \BackedEnum::class, true)) {
            if ((is_int($attribute) || is_string($attribute)) && null !== EnumHelper::tryFrom($enumType, $attribute)) {
                return $attribute;
            }
            throw new \InvalidArgumentException("enum $enumType does not has value $attributeText");
        }

        if (is_a($enumType, \UnitEnum::class, true)) {
            if (is_string($attribute) && EnumHelper::hasName($enumType, $attribute)) {
                return $attribute;
            }
            throw new \InvalidArgumentException("enum $enumType does not has name $attributeText");
        }
        throw new \InvalidArgumentException('attribute is not enum type');
    }

    /**
     * {@inheritdoc}
     */
    public function convertToEntityAttribute(mixed $dbData, ColumnInterface $column): mixed
    {
        if (null === $dbData || '' === $dbData) {
            return null;
        }
        $enumType = $column->getType()->getName();

        if (is_a($enumType, \BackedEnum::class, true)) {
            // PDO 在 MySQL emulated prepares 下会把 int 列读成字符串 '1'，
            // 而 EnumHelper::tryFrom 要求值类型与 backing type 严格一致，
            // 不走归一化会静默取不到 case
            $value = $this->toBackingValue($enumType, $dbData);
            $enum = null !== $value ? EnumHelper::tryFrom($enumType, $value) : null;
            if (null !== $enum) {
                return $enum;
            }
            throw new \InvalidArgumentException(sprintf('Invalid value %s for enum %s (column %s)', var_export($dbData, true), $enumType, $column->getName()));
        }

        if (is_a($enumType, \UnitEnum::class, true)) {
            $enum = is_string($dbData) ? EnumHelper::tryFromName($enumType, $dbData) : null;
            if (null !== $enum) {
                return $enum;
            }
            throw new \InvalidArgumentException(sprintf('Invalid name %s for enum %s (column %s)', var_export($dbData, true), $enumType, $column->getName()));
        }
        throw new \InvalidArgumentException('attribute is not enum type');
    }

    /**
     * 按 enum backing type 归一化数据库返回值.
     *
     * @param class-string<\BackedEnum> $enumType
     */
    private function toBackingValue(string $enumType, mixed $dbData): int|string|null
    {
        $backingType = (string) (new \ReflectionEnum($enumType))->getBackingType();
        if ('int' === $backingType) {
            return is_numeric($dbData) ? (int) $dbData : null;
        }

        return is_scalar($dbData) ? (string) $dbData : null;
    }
}
