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
use kuiper\db\attribute\Id;
use kuiper\db\attribute\NaturalId;
use kuiper\db\attribute\UpdateTimestamp;
use kuiper\db\Criteria;
use kuiper\db\criteria\CriteriaFilterInterface;
use kuiper\db\criteria\MetaModelCriteriaFilter;
use kuiper\helper\Arrays;

class MetaModel implements MetaModelInterface
{
    /**
     * @var MetaModelProperty[]
     */
    private array $properties = [];

    /**
     * @var Column[]
     */
    private array $columns = [];

    /**
     * @var array<class-string, Column|Column[]>
     */
    private array $annotatedColumns = [];

    private ?MetaModelProperty $idProperty = null;

    private ?MetaModelCriteriaFilter $expressionClauseFilter = null;

    /**
     * @var array<mixed>
     */
    private ?array $columnAlias = null;

    private ?string $naturalIdIndex = null;

    /**
     * @param array<mixed>             $properties
     * @param \ReflectionClass<object> $entityClass
     */
    public function __construct(
        private readonly string $table,
        private readonly \ReflectionClass $entityClass,
        array $properties,
    ) {
        /** @var MetaModelProperty $property */
        foreach ($properties as $property) {
            $this->properties[$property->getName()] = $property;
            if ($property->hasAttribute(Id::class)) {
                $this->idProperty = $property;
            }
            if ($property->hasAttribute(NaturalId::class)) {
                /** @var NaturalId $naturalIdAnnotation */
                $naturalIdAnnotation = $property->getAttribute(NaturalId::class);
                if (!empty($naturalIdAnnotation->getName())) {
                    $this->naturalIdIndex = $naturalIdAnnotation->getName();
                }
            }
            foreach ($property->getColumns() as $column) {
                $this->columns[$column->getName()] = $column;
                if ($column->isId()) {
                    /** @var array<int, Column> $idColumns */
                    $idColumns = $this->annotatedColumns[Id::class] ?? [];
                    $idColumns[] = $column;
                    $this->annotatedColumns[Id::class] = $idColumns;
                } elseif ($column->isNaturalId()) {
                    /** @var array<int, Column> $naturalIdColumns */
                    $naturalIdColumns = $this->annotatedColumns[NaturalId::class] ?? [];
                    $naturalIdColumns[] = $column;
                    $this->annotatedColumns[NaturalId::class] = $naturalIdColumns;
                }
                if ($column->isCreationTimestamp()) {
                    $this->annotatedColumns[CreationTimestamp::class] = $column;
                } elseif ($column->isUpdateTimestamp()) {
                    $this->annotatedColumns[UpdateTimestamp::class] = $column;
                }
            }
        }
        if (!isset($this->idProperty)) {
            throw new \InvalidArgumentException($entityClass->getName().' does not contain id');
        }
    }

    /**
     * {@inheritdoc}
     */
    public function getTable(): string
    {
        return $this->table;
    }

    /**
     * {@inheritdoc}
     *
     * @return \ReflectionClass<object>
     */
    public function getEntityClass(): \ReflectionClass
    {
        return $this->entityClass;
    }

    protected function checkEntityMatch(object $entity): void
    {
        if (!$this->getEntityClass()->isInstance($entity)) {
            throw new \InvalidArgumentException("Expected {$this->getEntityClass()->getName()}, got ".get_class($entity));
        }
    }

    /**
     * {@inheritdoc}
     *
     * @return array<mixed>
     */
    public function freeze(object $entity, bool $ignoreNull = true): array
    {
        $this->checkEntityMatch($entity);
        $columnValues = [];
        foreach ($this->columns as $name => $column) {
            $value = $column->getValue($entity);
            if ($this->isNull($value)) {
                $columnValues[$name] = null;
            } elseif (!$ignoreNull || isset($value)) {
                $columnValues[$name] = $value;
            }
        }

        return $columnValues;
    }

    /**
     * {@inheritdoc}
     *
     * @param array<mixed> $columnValues
     */
    public function thaw(array $columnValues): object
    {
        $entity = $this->createEntity();
        foreach ($columnValues as $column => $value) {
            if (isset($this->columns[$column], $value)) {
                $this->columns[$column]->setValue($entity, $value);
            }
        }

        return $entity;
    }

    /**
     * {@inheritdoc}
     */
    public function getValue($entity, string $columnName): mixed
    {
        $this->checkEntityMatch($entity);
        $this->requireColumn($columnName);

        return $this->columns[$columnName]->getValue($entity);
    }

    /**
     * {@inheritdoc}
     */
    public function setValue($entity, string $columnName, $value): void
    {
        $this->checkEntityMatch($entity);
        $this->requireColumn($columnName);
        $this->columns[$columnName]->setValue($entity, $value);
    }

    private function requireColumn(string $columnName): void
    {
        if (!isset($this->columns[$columnName])) {
            throw new \InvalidArgumentException(sprintf('Unknown column "%s" for %s', $columnName, $this->entityClass->getName()));
        }
    }

    /**
     * {@inheritdoc}
     */
    public function getCreationTimestamp(): ?string
    {
        $column = $this->annotatedColumns[CreationTimestamp::class] ?? null;

        return $column instanceof Column ? $column->getName() : null;
    }

    /**
     * {@inheritdoc}
     */
    public function getUpdateTimestamp(): ?string
    {
        $column = $this->annotatedColumns[UpdateTimestamp::class] ?? null;

        return $column instanceof Column ? $column->getName() : null;
    }

    /**
     * {@inheritdoc}
     */
    public function getNaturalIdIndex(): ?string
    {
        return $this->naturalIdIndex;
    }

    /**
     * {@inheritdoc}
     *
     * @return array<mixed>
     */
    public function idToPrimaryKey($id): array
    {
        if (null === $this->idProperty) {
            throw new \RuntimeException('Entity has no id property');
        }

        return $this->idProperty->getColumnValues($id);
    }

    /**
     * {@inheritdoc}
     */
    public function getAutoIncrement(): ?string
    {
        /** @var Column[] $idColumns */
        $idColumns = $this->annotatedColumns[Id::class];
        if (1 === count($idColumns) && $idColumns[0]->isGeneratedValue()) {
            return $idColumns[0]->getName();
        }

        return null;
    }

    /**
     * {@inheritdoc}
     */
    public function getIdValues(object $entity): ?array
    {
        $this->checkEntityMatch($entity);

        return $this->getUniqueKeyValues($entity, Id::class);
    }

    /**
     * {@inheritdoc}
     */
    public function getNaturalIdValues(object $entity): ?array
    {
        $this->checkEntityMatch($entity);

        return $this->getUniqueKeyValues($entity, NaturalId::class);
    }

    /**
     * {@inheritdoc}
     */
    public function getUniqueKey(object $entity, string $joiner = "\x01", bool $ignoreCase = true): string
    {
        $this->checkEntityMatch($entity);
        $values = $this->getUniqueKeyValues($entity, NaturalId::class);
        if (null === $values) {
            throw new \InvalidArgumentException($this->getEntityClass()->getName().' does not has natural id');
        }

        // implode 对元素做与 (string) 一致的转换，stringifyValue 复刻该语义
        $key = implode($joiner, array_map(self::stringifyValue(...), $values));

        return $ignoreCase ? strtolower($key) : $key;
    }

    /**
     * 复刻 implode 元素转换（即 (string) 强转）的语义；
     * 数组和无法字符串化的对象在原实现中会告警或抛错，这里返回空串.
     */
    private static function stringifyValue(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_scalar($value)) {
            return (string) $value;
        }
        if (null === $value) {
            return '';
        }

        return $value instanceof \Stringable ? $value->__toString() : '';
    }

    /**
     * @return array<mixed>
     */
    protected function getUniqueKeyValues(object $entity, string $idAnnotation): ?array
    {
        if (!isset($this->annotatedColumns[$idAnnotation])) {
            return null;
        }
        $annotated = $this->annotatedColumns[$idAnnotation] ?? [];
        $columns = $annotated instanceof Column ? [$annotated] : $annotated;
        $values = $this->getColumnValues($entity, $columns) ?? [];
        $nonNullValues = Arrays::filter($values);
        if (empty($nonNullValues)) {
            return null;
        }
        if (count($nonNullValues) !== count($values)) {
            $nullKeys = array_filter(array_keys($values), static function ($key) use ($values): bool {
                return !isset($values[$key]);
            });
            throw new \InvalidArgumentException('Entity contains null value in unique key columns: '.implode(',', $nullKeys));
        }

        return $values;
    }

    /**
     * {@inheritdoc}
     */
    public function getId(object $entity)
    {
        $this->checkEntityMatch($entity);
        if (null === $this->idProperty) {
            throw new \RuntimeException('Entity has no id property');
        }

        return $this->idProperty->getValue($entity);
    }

    /**
     * {@inheritdoc}
     */
    public function getColumnNames(): array
    {
        return array_keys($this->columns);
    }

    /**
     * {@inheritdoc}
     */
    public function getColumns(): array
    {
        return array_values($this->columns);
    }

    /**
     * {@inheritdoc}
     */
    public function getProperty(string $propertyPath): ?MetaModelProperty
    {
        $parts = explode(MetaModelProperty::PATH_SEPARATOR, $propertyPath, 2);
        if (!isset($this->properties[$parts[0]])) {
            return null;
        }
        if (1 === count($parts)) {
            return $this->properties[$propertyPath] ?? null;
        }

        return $this->properties[$parts[0]]->getSubProperty($parts[1]);
    }

    /**
     * {@inheritdoc}
     */
    public function filterCriteria(Criteria $criteria): Criteria
    {
        return $criteria->filter($this->getCriteriaFilter())
            ->alias($this->getColumnAlias());
    }

    /**
     * @param object   $entity
     * @param Column[] $columns
     *
     * @return array<mixed>
     */
    protected function getColumnValues(object $entity, array $columns): ?array
    {
        $values = [];
        foreach ($columns as $column) {
            $values[$column->getName()] = $column->getValue($entity);
        }

        return $values;
    }

    /**
     * @throws \ReflectionException
     */
    protected function createEntity(): object
    {
        return $this->entityClass->newInstanceWithoutConstructor();
    }

    protected function isNull(mixed $value): bool
    {
        return $value instanceof NullValue;
    }

    protected function getCriteriaFilter(): CriteriaFilterInterface
    {
        if (null === $this->expressionClauseFilter) {
            $this->expressionClauseFilter = new MetaModelCriteriaFilter($this);
        }

        return $this->expressionClauseFilter;
    }

    /**
     * @return array<mixed>
     */
    protected function getColumnAlias(): array
    {
        if (null === $this->columnAlias) {
            $this->columnAlias = [];
            foreach ($this->getColumns() as $column) {
                $this->columnAlias[$column->getPropertyPath()] = $column->getName();
            }
        }

        return $this->columnAlias;
    }
}
