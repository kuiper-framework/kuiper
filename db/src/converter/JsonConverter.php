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

class JsonConverter implements AttributeConverterInterface
{
    public function __construct(
        private readonly bool $assoc = true,
        private readonly int $options = (JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function convertToDatabaseColumn(mixed $attribute, ColumnInterface $column): mixed
    {
        // 序列化是信任边界：非法 UTF-8 / 循环引用必须显式暴露，
        // 静默返回 null 会把整个属性值替换成 NULL 写库
        try {
            return json_encode($attribute, $this->options | JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException(sprintf('Unable to encode value for column %s: %s', $column->getName(), $e->getMessage()), 0, $e);
        }
    }

    /**
     * {@inheritdoc}
     */
    public function convertToEntityAttribute(mixed $dbData, ColumnInterface $column): mixed
    {
        if (!is_string($dbData)) {
            return null;
        }

        try {
            return json_decode($dbData, $this->assoc, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException(sprintf('Unable to decode database value for column %s: %s', $column->getName(), $e->getMessage()), 0, $e);
        }
    }
}
