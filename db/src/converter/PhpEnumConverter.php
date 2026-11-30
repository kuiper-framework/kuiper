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
            return is_int($dbData) || is_string($dbData) ? EnumHelper::tryFrom($enumType, $dbData) : null;
        }

        if (is_a($enumType, \UnitEnum::class, true)) {
            return is_string($dbData) ? EnumHelper::tryFromName($enumType, $dbData) : null;
        }
        throw new \InvalidArgumentException('attribute is not enum type');
    }
}
