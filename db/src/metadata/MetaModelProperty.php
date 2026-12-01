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

use kuiper\db\attribute\Attribute;
use kuiper\db\converter\AttributeConverterInterface;
use kuiper\db\exception\MetaModelException;
use kuiper\reflection\ReflectionTypeInterface;

class MetaModelProperty
{
    public const PATH_SEPARATOR = '.';

    private ?Column $column = null;

    /**
     * @var MetaModelProperty[]
     */
    private array $children = [];

    /**
     * @var \ReflectionClass<object>|null
     */
    private ?\ReflectionClass $modelClass = null;

    private readonly string $path;

    /**
     * @var MetaModelProperty[]
     */
    private readonly array $ancestors;

    /**
     * @param \ReflectionProperty     $property
     * @param ReflectionTypeInterface $type
     * @param MetaModelProperty|null  $parent
     * @param Attribute[]             $attributes
     *
     * @throws MetaModelException|\ReflectionException
     */
    public function __construct(
        private readonly \ReflectionProperty $property,
        private readonly ReflectionTypeInterface $type,
        private readonly ?MetaModelProperty $parent,
        private readonly array $attributes,
    ) {
        $this->path = (null !== $parent ? $parent->getPath().self::PATH_SEPARATOR : '').$property->getName();

        // 按「最外层优先」收集祖先链（根实体属性在前），保证 setValue() 从
        // 根实体逐层向下创建内嵌对象时，每个属性都声明在当前对象所属类上
        $ancestors = [];
        $metaProperty = $this->parent;
        while (null !== $metaProperty) {
            if (null === $metaProperty->modelClass) {
                if (!$metaProperty->type->isClass()) {
                    throw new MetaModelException($metaProperty->type.' not class');
                }
                /** @var class-string $modelClass */
                $modelClass = $metaProperty->type->getName();
                $metaProperty->modelClass = new \ReflectionClass($modelClass);
            }
            $ancestors[] = $metaProperty;
            $metaProperty = $metaProperty->parent;
        }

        $this->ancestors = array_reverse($ancestors);
    }

    public function getName(): string
    {
        return $this->property->getName();
    }

    public function getType(): ReflectionTypeInterface
    {
        return $this->type;
    }

    /**
     * @return MetaModelProperty
     */
    public function getParent(): ?MetaModelProperty
    {
        return $this->parent;
    }

    /**
     * @return Column[]
     */
    public function getColumns(): array
    {
        if (null !== $this->column) {
            return [$this->column];
        }

        return array_merge(...array_map(static function (MetaModelProperty $property): array {
            return $property->getColumns();
        }, array_values($this->children)));
    }

    /**
     * @param mixed $propertyValue
     *
     * @return array<mixed>
     */
    public function getColumnValues(mixed $propertyValue): array
    {
        if (null !== $this->column) {
            return [
                $this->column->getName() => isset($propertyValue)
                    ? $this->column->getConverter()->convertToDatabaseColumn($propertyValue, $this->column)
                    : null,
            ];
        }
        if (!is_object($propertyValue)) {
            throw new \InvalidArgumentException("Expected {$this->getFullName()} type of {$this->type}, got ".gettype($propertyValue));
        }
        if ($this->type->isClass() && !is_a($propertyValue, $this->type->getName())) {
            throw new \InvalidArgumentException("Expected {$this->getFullName()} type of {$this->type}, got ".get_class($propertyValue));
        }

        return array_merge(...array_map(static function (MetaModelProperty $child) use ($propertyValue): array {
            // 未初始化的 typed property 不能直接读取，视为「未赋值」，其子列按 null 处理
            if (!$child->property->isInitialized($propertyValue)) {
                return $child->nullColumnValues();
            }

            return $child->getColumnValues($child->property->getValue($propertyValue));
        }, array_values($this->children)));
    }

    public function getValue(object $entity): mixed
    {
        if (null !== $this->parent) {
            $value = $this->parent->getValue($entity);
            if (!is_object($value)) {
                return null;
            }
            $entity = $value;
        }
        // 非空 typed property 在未赋值时是「未初始化」状态，直接读取会抛 Error
        if (!$this->property->isInitialized($entity)) {
            return null;
        }

        return $this->property->getValue($entity);
    }

    public function setValue(object $entity, mixed $value): void
    {
        $model = $entity;
        foreach ($this->ancestors as $path) {
            // 未初始化的 typed property 视为「未赋值」，需要新建内嵌实例
            $propertyValue = $path->property->isInitialized($model)
                ? $path->property->getValue($model)
                : null;
            if (!is_object($propertyValue)) {
                if (null === $path->modelClass) {
                    throw new \RuntimeException('Model class is not resolved');
                }
                $propertyValue = $path->modelClass->newInstanceWithoutConstructor();
                $path->property->setValue($model, $propertyValue);
            }
            $model = $propertyValue;
        }

        $this->property->setValue($model, $value);
    }

    /**
     * 属性未赋值时对应的列值，全部按 null 处理.
     *
     * @return array<mixed>
     */
    private function nullColumnValues(): array
    {
        if (null !== $this->column) {
            return [$this->column->getName() => null];
        }

        return array_merge(...array_map(
            static fn (MetaModelProperty $child): array => $child->nullColumnValues(),
            array_values($this->children)
        ));
    }

    /**
     * 属性是否声明了默认值.
     */
    public function hasDefaultValue(): bool
    {
        return $this->property->hasDefaultValue();
    }

    /**
     * 属性声明的默认值，未声明时返回 null.
     */
    public function getDefaultValue(): mixed
    {
        if (!$this->property->hasDefaultValue()) {
            return null;
        }

        return $this->property->getDefaultValue();
    }

    /**
     * @template T
     *
     * @param class-string<T> $attributeName
     *
     * @return T|null
     */
    public function getAttribute(string $attributeName)
    {
        foreach ($this->attributes as $attribute) {
            if ($attribute instanceof $attributeName) {
                return $attribute;
            }
        }

        return $this->parent?->getAttribute($attributeName);
    }

    public function hasAttribute(string $attributeName): bool
    {
        /** @var class-string $attributeName */

        return null !== $this->getAttribute($attributeName);
    }

    /**
     * @return \ReflectionClass<object>
     */
    public function getEntityClass(): \ReflectionClass
    {
        return null !== $this->parent
            ? $this->parent->getEntityClass()
            : $this->property->getDeclaringClass();
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getFullName(): string
    {
        return $this->getEntityClass()->getName().'.'.$this->getPath();
    }

    public function getSubProperty(string $path): ?MetaModelProperty
    {
        $parts = explode(self::PATH_SEPARATOR, $path, 2);
        if (!isset($this->children[$parts[0]])) {
            return null;
        }
        if (1 === count($parts)) {
            return $this->children[$path] ?? null;
        }

        return $this->children[$parts[0]]->getSubProperty($parts[1]);
    }

    public function createColumn(string $columnName, AttributeConverterInterface $attributeConverter): void
    {
        $this->column = new Column($columnName, $this, $attributeConverter);
    }

    /**
     * @param MetaModelProperty[] $children
     */
    public function setChildren(array $children): void
    {
        foreach ($children as $child) {
            $this->children[$child->getName()] = $child;
        }
    }
}
