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

use kuiper\db\DateTimeFactoryInterface;
use kuiper\db\exception\MetaModelException;
use kuiper\db\metadata\ColumnInterface;

abstract class AbstractDateTimeConverter implements AttributeConverterInterface
{
    public function __construct(protected readonly DateTimeFactoryInterface $dateTimeFactory)
    {
    }

    /**
     * {@inheritdoc}
     */
    public function convertToDatabaseColumn(mixed $attribute, ColumnInterface $column): string
    {
        if ($attribute instanceof \DateTimeInterface) {
            return $this->format($attribute);
        }
        // null 直通为空串（列空值），非标量属于类型错误，必须显式暴露
        if (!is_scalar($attribute)) {
            if (null === $attribute) {
                return '';
            }
            throw new \InvalidArgumentException(sprintf('Expected DateTimeInterface or scalar for column %s, got %s', $column->getName(), get_debug_type($attribute)));
        }

        return (string) $attribute;
    }

    /**
     * {@inheritdoc}
     */
    public function convertToEntityAttribute(mixed $dbData, ColumnInterface $column): ?\DateTimeInterface
    {
        if (!is_string($dbData)) {
            return null;
        }
        try {
            $time = $this->dateTimeFactory->stringToTime($dbData);
        } catch (\Exception $e) {
            throw new MetaModelException(sprintf("Unparsable date '%s' for column %s", $dbData, $column->getName()), 0, $e);
        }
        if (null === $time) {
            throw new MetaModelException(sprintf("Unparsable date '%s' for column %s", $dbData, $column->getName()));
        }

        return $time;
    }

    protected function format(\DateTimeInterface $attribute): string
    {
        return $this->dateTimeFactory->timeToString($attribute);
    }
}
