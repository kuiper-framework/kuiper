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

use kuiper\db\attribute\Id;
use kuiper\db\attribute\NaturalId;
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
     * @var Column[]
     */
    private array $idColumns = [];

    /**
     * @var Column[]
     */
    private array $naturalIdColumns = [];

    private ?Column $creationTimestampColumn = null;

    private ?Column $updateTimestampColumn = null;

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
                    $this->idColumns[] = $column;
                } elseif ($column->isNaturalId()) {
                    $this->naturalIdColumns[] = $column;
                }
                if ($column->isCreationTimestamp()) {
                    $this->creationTimestampColumn = $column;
                } elseif ($column->isUpdateTimestamp()) {
                    $this->updateTimestampColumn = $column;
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
        return $this->creationTimestampColumn?->getName();
    }

    /**
     * {@inheritdoc}
     */
    public function getUpdateTimestamp(): ?string
    {
        return $this->updateTimestampColumn?->getName();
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
        if (1 === count($this->idColumns) && $this->idColumns[0]->isGeneratedValue()) {
            return $this->idColumns[0]->getName();
        }

        return null;
    }

    /**
     * {@inheritdoc}
     */
    public function getIdValues(object $entity): ?array
    {
        $this->checkEntityMatch($entity);

        return $this->getUniqueKeyValuesByColumns($entity, $this->idColumns);
    }

    /**
     * {@inheritdoc}
     */
    public function getNaturalIdValues(object $entity): ?array
    {
        $this->checkEntityMatch($entity);

        return $this->getUniqueKeyValuesByColumns($entity, $this->naturalIdColumns);
    }

    /**
     * {@inheritdoc}
     */
    public function getUniqueKey(object $entity, string $joiner = "\x01", bool $ignoreCase = true): string
    {
        $this->checkEntityMatch($entity);
        $values = $this->getUniqueKeyValuesByColumns($entity, $this->naturalIdColumns);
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
     * @param Column[] $columns
     *
     * @return array<mixed>|null
     */
    protected function getUniqueKeyValuesByColumns(object $entity, array $columns): ?array
    {
        if (empty($columns)) {
            return null;
        }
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
