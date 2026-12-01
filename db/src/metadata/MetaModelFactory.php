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
use kuiper\db\attribute\Column as ColumnAttribute;
use kuiper\db\attribute\Convert;
use kuiper\db\attribute\Embeddable;
use kuiper\db\attribute\Enumerated;
use kuiper\db\attribute\Repository;
use kuiper\db\attribute\Table;
use kuiper\db\attribute\Transient;
use kuiper\db\converter\AttributeConverterInterface;
use kuiper\db\converter\AttributeConverterRegistry;
use kuiper\db\converter\PhpEnumConverter;
use kuiper\db\exception\MetaModelException;
use kuiper\reflection\ReflectionDocBlockFactoryInterface;
use kuiper\reflection\ReflectionTypeInterface;

class MetaModelFactory implements MetaModelFactoryInterface
{
    /**
     * @var MetaModelInterface[]
     */
    private array $cache = [];

    public function __construct(
        private readonly AttributeConverterRegistry $attributeConverterRegistry,
        private readonly NamingStrategyInterface $namingStrategy,
        private readonly ReflectionDocBlockFactoryInterface $reflectionDocBlockFactory,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function create(string $entityClass): MetaModelInterface
    {
        return $this->getOrCreateMetaModel(new \ReflectionClass($entityClass));
    }

    /**
     * {@inheritdoc}
     */
    public function createFromRepository(string $repositoryClass): MetaModelInterface
    {
        return $this->getOrCreateMetaModel($this->getEntityClass(new \ReflectionClass($repositoryClass)));
    }

    /**
     * @param \ReflectionClass<object> $entityClass
     */
    private function getOrCreateMetaModel(\ReflectionClass $entityClass): MetaModelInterface
    {
        if (isset($this->cache[$entityClass->getName()])) {
            return $this->cache[$entityClass->getName()];
        }

        return $this->cache[$entityClass->getName()] = new MetaModel(
            $this->getTableName($entityClass),
            $entityClass,
            $this->getProperties($entityClass, null)
        );
    }

    /**
     * @param \ReflectionClass<object> $reflectionClass
     *
     * @return \ReflectionClass<object>
     */
    private function getEntityClass(\ReflectionClass $reflectionClass): \ReflectionClass
    {
        $attributes = $reflectionClass->getAttributes(Repository::class);
        if (0 === count($attributes)) {
            foreach ($reflectionClass->getInterfaces() as $interface) {
                $attributes = $interface->getAttributes(Repository::class);
                if (count($attributes) > 0) {
                    break;
                }
            }
        }
        if (0 === count($attributes)) {
            throw new \InvalidArgumentException($reflectionClass->getName().' should annotation with @'.Repository::class);
        }

        /** @var Repository $attribute */
        $attribute = $attributes[0]->newInstance();

        $entityClass = $attribute->getEntityClass();
        if (!class_exists($entityClass)) {
            throw new MetaModelException("Entity class '$entityClass' does not exist");
        }

        return new \ReflectionClass($entityClass);
    }

    /**
     * @param \ReflectionClass<object> $entityClass
     */
    private function getTableName(\ReflectionClass $entityClass): string
    {
        $context = new NamingContext();
        $context->setEntityClass($entityClass);

        $attributes = $entityClass->getAttributes(Table::class);
        if (count($attributes) > 0) {
            /** @var Table $attribute */
            $attribute = $attributes[0]->newInstance();
            $context->setAnnotationValue($attribute->getName());
        }

        return $this->namingStrategy->toTableName($context);
    }

    /**
     * @param \ReflectionClass<object> $modelClass
     *
     * @return array<MetaModelProperty>
     */
    private function getProperties(\ReflectionClass $modelClass, ?MetaModelProperty $parent): array
    {
        $metaProperties = [];
        foreach ($modelClass->getProperties() as $property) {
            if ($property->isStatic()) {
                continue;
            }
            $attributes = $property->getAttributes(Transient::class);
            if (count($attributes) > 0) {
                continue;
            }
            $attributes = array_map(static function (\ReflectionAttribute $attribute) {
                return $attribute->newInstance();
            }, $property->getAttributes(Attribute::class, \ReflectionAttribute::IS_INSTANCEOF));
            $metaProperties[] = $this->createProperty($property, $attributes, $parent);
        }

        return $metaProperties;
    }

    /**
     * @param Attribute[] $attributes
     *
     * @throws MetaModelException
     * @throws \ReflectionException
     */
    private function createProperty(\ReflectionProperty $property, array $attributes, ?MetaModelProperty $parent): MetaModelProperty
    {
        $type = $this->reflectionDocBlockFactory->createPropertyDocBlock($property)->getType();
        // #[Enumerated] 已废弃且不再被读取，运行期提示避免 v0.7 升级后存储语义静默改变
        if (count($property->getAttributes(Enumerated::class)) > 0) {
            @trigger_error(sprintf('%s.%s uses deprecated #[Enumerated] attribute, it is no longer read since v0.9; enum conversion is handled by PhpEnumConverter automatically', $property->getDeclaringClass()->getName(), $property->getName()), E_USER_DEPRECATED);
        }
        $metaProperty = new MetaModelProperty($property, $type, $parent, $attributes);
        $attributeConverter = $this->getAttributeConverter($metaProperty);
        if (null !== $attributeConverter) {
            $this->createColumn($property, $metaProperty, $attributeConverter);
        } else {
            $this->createEmbeddableProperty($metaProperty, $type);
        }

        return $metaProperty;
    }

    private function createColumn(\ReflectionProperty $property, MetaModelProperty $metaProperty, AttributeConverterInterface $attributeConverter): void
    {
        $namingContext = new NamingContext();
        $namingContext->setEntityClass($metaProperty->getEntityClass());

        $columnAttributes = $property->getAttributes(ColumnAttribute::class);
        if (count($columnAttributes) > 0) {
            /** @var ColumnAttribute $columnAttribute */
            $columnAttribute = $columnAttributes[0]->newInstance();
            $namingContext->setAnnotationValue($columnAttribute->getName());
        }
        $namingContext->setPropertyName($property->getName());
        $columnName = $this->namingStrategy->toColumnName($namingContext);
        $metaProperty->createColumn($columnName, $attributeConverter);
    }

    private function createEmbeddableProperty(MetaModelProperty $metaProperty, ReflectionTypeInterface $type): void
    {
        if (!$type->isClass()) {
            throw new MetaModelException(sprintf('Unsupported type %s for %s property %s', $type->getName(), $metaProperty->getEntityClass()->getName(), $metaProperty->getPath()));
        }
        $embeddableClass = $type->getName();
        if (!class_exists($embeddableClass)) {
            throw new MetaModelException(sprintf('%s property %s type class %s does not exist', $metaProperty->getEntityClass()->getName(), $metaProperty->getPath(), $embeddableClass));
        }
        $reflectionClass = new \ReflectionClass($embeddableClass);
        if (0 === count($reflectionClass->getAttributes(Embeddable::class))) {
            throw new MetaModelException(sprintf('%s property %s type class %s is not annotated with %s', $metaProperty->getEntityClass()->getName(), $metaProperty->getPath(), $type->getName(), Embeddable::class));
        }

        $metaProperty->setChildren($this->getProperties($reflectionClass, $metaProperty));
    }

    private function getAttributeConverter(MetaModelProperty $metaProperty): ?AttributeConverterInterface
    {
        $converter = $metaProperty->getAttribute(Convert::class);
        if (null !== $converter) {
            $attributeConverter = $this->attributeConverterRegistry->get($converter->getConverter());
            if (null === $attributeConverter) {
                // 转换器没注册时直接报错，避免落到「类型不支持」分支掩盖真正原因
                throw new MetaModelException(sprintf('Converter %s for %s property %s is not registered', $converter->getConverter(), $metaProperty->getEntityClass()->getName(), $metaProperty->getPath()));
            }

            return $attributeConverter;
        }
        if ($metaProperty->getType()->isClass()
                && is_a($metaProperty->getType()->getName(), \UnitEnum::class, true)) {
            // 默认转换器在注册表按 UnitEnum::class 注册，允许使用者覆盖
            return $this->attributeConverterRegistry->get(\UnitEnum::class) ?? new PhpEnumConverter();
        }

        return $this->attributeConverterRegistry->get($metaProperty->getType()->getName());
    }
}
