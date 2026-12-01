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
use Symfony\Component\Serializer\SerializerInterface;

/**
 * @deprecated 与 {@see JsonObjectConverter} 职责重复（且本类缺
 *             is_string 守卫），全仓库零注册零调用。将在下个大版本删除，
 *             请改用 JsonObjectConverter。
 */
class ObjectConverter implements AttributeConverterInterface
{
    public function __construct(
        private readonly SerializerInterface $serializer,
        private readonly string $format = 'json',
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function convertToDatabaseColumn(mixed $attribute, ColumnInterface $column): mixed
    {
        return $this->serializer->serialize($attribute, $this->format);
    }

    /**
     * {@inheritdoc}
     */
    public function convertToEntityAttribute(mixed $dbData, ColumnInterface $column): mixed
    {
        return $this->serializer->deserialize($dbData, $column->getType()->getName(), $this->format);
    }
}
