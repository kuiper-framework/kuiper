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

namespace kuiper\db\metadata;

use kuiper\db\attribute\CreationTimestamp;
use kuiper\db\attribute\GeneratedValue;
use kuiper\db\attribute\Id;
use kuiper\db\attribute\NaturalId;
use kuiper\db\attribute\UpdateTimestamp;
use kuiper\db\converter\AttributeConverterInterface;
use kuiper\reflection\ReflectionTypeInterface;

class Column implements ColumnInterface
{
    private string $generateStrategy = '';

    public function __construct(
        private readonly string $name,
        private readonly MetaModelProperty $property,
        private readonly AttributeConverterInterface $converter,
    ) {
        $generatedValue = $property->getAttribute(GeneratedValue::class);
        if (null !== $generatedValue) {
            $this->generateStrategy = $generatedValue->getType();
        }
    }

    public function getProperty(): MetaModelProperty
    {
        return $this->property;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getPropertyPath(): string
    {
        return $this->property->getPath();
    }

    public function getValue(object $entity): mixed
    {
        return $this->convertToDatabaseValue($this->property->getValue($entity));
    }

    /**
     * 把属性值转换为列值（入库方向），null 直接透传不进入 converter.
     */
    public function convertToDatabaseValue(mixed $value): mixed
    {
        return null === $value ? null : $this->converter->convertToDatabaseColumn($value, $this);
    }

    public function setValue(object $entity, mixed $value): void
    {
        $attributeValue = isset($value) ? $this->converter->convertToEntityAttribute($value, $this) : null;
        if (null === $attributeValue && !$this->getType()->allowsNull()) {
            // 非 nullable 的 typed 属性写 null 会抛 PHP 原生 TypeError（如
            // public int $col = 0 读到 NULL 列值），让实现与 thaw 的声明一致：
            // 跳过赋值，属性保持声明默认值（旧行为），不让 TypeError 泄漏到读路径
            return;
        }
        $this->property->setValue($entity, $attributeValue);
    }

    public function getConverter(): AttributeConverterInterface
    {
        return $this->converter;
    }

    public function getType(): ReflectionTypeInterface
    {
        return $this->property->getType();
    }

    public function isId(): bool
    {
        return $this->property->hasAttribute(Id::class);
    }

    public function isGeneratedValue(): bool
    {
        return '' !== $this->generateStrategy;
    }

    public function isNaturalId(): bool
    {
        return $this->property->hasAttribute(NaturalId::class);
    }

    public function isCreationTimestamp(): bool
    {
        return $this->property->hasAttribute(CreationTimestamp::class);
    }

    public function isUpdateTimestamp(): bool
    {
        return $this->property->hasAttribute(UpdateTimestamp::class);
    }
}
