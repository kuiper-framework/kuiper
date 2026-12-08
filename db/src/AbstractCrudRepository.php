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

namespace kuiper\db;

use kuiper\db\exception\ExecutionFailException;
use kuiper\db\metadata\MetaModelFactoryInterface;
use kuiper\db\metadata\MetaModelInterface;
use kuiper\db\metadata\MetaModelProperty;
use kuiper\helper\Arrays;
use kuiper\swoole\coroutine\Coroutine;

abstract class AbstractCrudRepository implements CrudRepositoryInterface
{
    private const DB_LAST_STATEMENT = '__dbLastStatement';

    protected readonly MetaModelInterface $metaModel;

    private ?StatementInterface $lastStatement = null;

    public function __construct(
        private readonly QueryBuilderInterface $queryBuilder,
        MetaModelFactoryInterface $metaModelFactory,
        private readonly DateTimeFactoryInterface $dateTimeFactory,
    ) {
        $this->metaModel = $metaModelFactory->createFromRepository(get_class($this));
    }

    /**
     * {@inheritdoc}
     */
    public function insert(object $entity): object
    {
        $this->checkEntityClassMatch($entity);
        $stmt = $this->buildInsertStatement($entity);
        $this->doExecute($stmt);

        $autoIncrementColumn = $this->metaModel->getAutoIncrement();
        if (null !== $autoIncrementColumn && $this->isIdUnset($entity)) {
            $lastInsertId = $stmt->getLastInsertId();
            if (null !== $lastInsertId) {
                $this->metaModel->setValue($entity, $autoIncrementColumn, $lastInsertId);
            }
        }

        return $entity;
    }

    /**
     * {@inheritdoc}
     *
     * @param array<int, object> $entities
     *
     * @return array<object>
     */
    public function batchInsert(array $entities): array
    {
        if (empty($entities)) {
            return [];
        }
        if (1 === count($entities)) {
            reset($entities);

            return [$this->insert(current($entities))];
        }
        $stmt = $this->queryBuilder->insert($this->getTableName());
        $autoIncrementColumn = $this->metaModel->getAutoIncrement();
        foreach ($entities as $entity) {
            $this->checkEntityClassMatch($entity);
        }
        if (null !== $autoIncrementColumn) {
            // 回填假设自增值连续，混合显式 id 与自增 id 时数据库生成值不连续
            // （显式值会推进计数器），回填会得到错误的 id
            $unsetCount = count(array_filter(
                $entities,
                fn (object $entity): bool => $this->isIdUnset($entity)
            ));
            if (0 < $unsetCount && $unsetCount < count($entities)) {
                throw new \InvalidArgumentException('Cannot batch insert entities with mixed assigned and unassigned primary keys');
            }
        }
        foreach ($entities as $entity) {
            $this->setCreationTimestamp($entity);
            $this->setUpdateTimestamp($entity);
            $cols = $this->metaModel->freeze($entity, false);
            if (null !== $autoIncrementColumn && $this->isIdUnset($entity)) {
                // 自增列尚未赋值时整列剔除，交给数据库生成。
                // 不能显式写 NULL：pgsql 的 IDENTITY 列会拒绝
                unset($cols[$autoIncrementColumn]);
            }

            $stmt->addRow($cols);
        }
        $this->doExecute($stmt);
        if (null !== $autoIncrementColumn) {
            $lastInsertId = $stmt->getLastInsertId();
            if (null !== $lastInsertId) {
                // 批量插入的自增值是连续的。lastInsertId 指向哪一行随驱动而异：
                // MySQL 的 LAST_INSERT_ID() 返回第一条生成的值，其余驱动
                // （pgsql 的 lastval、sqlite 的 last_insert_rowid）返回最后一条
                $unsetEntities = array_values(array_filter(
                    $entities,
                    fn (object $entity): bool => $this->isIdUnset($entity)
                ));
                $firstId = $this->lastInsertIdRefersToFirstRow()
                    ? (int) $lastInsertId
                    : (int) $lastInsertId - count($unsetEntities) + 1;
                foreach ($unsetEntities as $i => $entity) {
                    $this->metaModel->setValue($entity, $autoIncrementColumn, $firstId + $i);
                }
            }
        }

        return $entities;
    }

    /**
     * {@inheritdoc}
     */
    public function update(object $entity): object
    {
        $this->checkEntityClassMatch($entity);

        $uniqueKeys = $this->getUniqueKeyValues($entity);
        if (!isset($uniqueKeys)) {
            throw new \InvalidArgumentException('Unique key is not set');
        }
        // 主键仍是声明时的默认值（如 public int $id = 0）时不能拿它定位记录，
        // 否则会生成 WHERE id = 0 的更新
        if ($this->isIdUnset($entity)) {
            throw new \InvalidArgumentException('Primary key of '.get_class($entity).' is not assigned, the entity cannot be updated');
        }
        $stmt = $this->buildUpdateStatement($entity, $uniqueKeys);
        $this->doExecute($stmt);

        return $entity;
    }

    /**
     * {@inheritdoc}
     *
     * @param array<int, object> $entities
     *
     * @return array<object>
     */
    public function batchUpdate(array $entities): array
    {
        if (empty($entities)) {
            return [];
        }
        if (1 === count($entities)) {
            reset($entities);

            return [$this->update(current($entities))];
        }
        $this->doExecute($this->buildBatchUpdateStatement($entities));

        return $entities;
    }

    /**
     * {@inheritdoc}
     */
    public function save(object $entity): object
    {
        $this->checkEntityClassMatch($entity);

        if (!$this->isIdUnset($entity)) {
            return $this->update($entity);
        }

        return $this->insert($entity);
    }

    /**
     * @param array<int, object> $entities
     *
     * @return array<object>
     */
    public function batchSave(array $entities): array
    {
        $inserts = [];
        $updates = [];
        foreach ($entities as $entity) {
            $this->checkEntityClassMatch($entity);
            if ($this->isIdUnset($entity)) {
                $inserts[] = $entity;
            } else {
                $updates[] = $entity;
            }
        }
        $this->batchInsert($inserts);
        $this->batchUpdate($updates);

        return $entities;
    }

    /**
     * {@inheritdoc}
     *
     * @param array<mixed> $criteria
     * @param array<mixed> $update
     */
    public function updateBy($criteria, $update): void
    {
        $stmt = $this->queryBuilder->update($this->getTableName());

        $stmt = $this->buildStatement($stmt, $criteria);
        if (is_array($update)) {
            $cols = [];
            foreach ($update as $column => $value) {
                $property = $this->metaModel->getProperty($column);
                if (null !== $property) {
                    foreach ($property->getColumnValues($value) as $name => $columnValue) {
                        $cols[$name] = $columnValue;
                    }
                } else {
                    $cols[$column] = $value;
                }
            }
            $stmt->cols($cols);
        } elseif (is_callable($update)) {
            $stmt = $update($stmt);
        } else {
            throw new \InvalidArgumentException('Expected array or callable, got '.gettype($update));
        }
        $this->doExecute($stmt);
    }

    /**
     * {@inheritdoc}
     */
    public function updateByNaturalId(object $entity): int
    {
        $this->checkEntityClassMatch($entity);

        $naturalIdValues = $this->metaModel->getNaturalIdValues($entity);
        if (null === $naturalIdValues) {
            throw new \InvalidArgumentException('Natural id of '.get_class($entity).' is not set');
        }
        // 与 update() 的差异：不做 isIdUnset 主键卫语句检查，定位键只有唯一键
        // （主键列不在 SET 段里，实体上的主键值不影响落库内容）
        $stmt = $this->buildUpdateStatement($entity, $naturalIdValues);
        $this->doExecute($stmt);

        return $stmt->rowCount();
    }

    /**
     * {@inheritdoc}
     */
    public function findById(mixed $id): ?object
    {
        return $this->findFirstBy($this->metaModel->idToPrimaryKey($id));
    }

    /**
     * {@inheritdoc}
     */
    public function existsById(mixed $id): bool
    {
        return $this->count($this->metaModel->idToPrimaryKey($id)) > 0;
    }

    /**
     * {@inheritdoc}
     *
     * @param array<mixed> $criteria
     */
    public function findFirstBy(mixed $criteria): ?object
    {
        $stmt = $this->buildQueryStatement($criteria)->limit(1)
            ->offset(0);
        $row = $this->doQuery($stmt)->fetch(\PDO::FETCH_ASSOC);
        if (is_array($row)) {
            return $this->metaModel->thaw($row);
        }

        return null;
    }

    /**
     * {@inheritdoc}
     */
    public function findByNaturalId(object $example): ?object
    {
        $this->checkEntityClassMatch($example);

        $criteria = $this->metaModel->getNaturalIdValues($example);
        if (!isset($criteria)) {
            throw new \InvalidArgumentException('Cannot extract unique constraint from input');
        }

        return $this->findFirstBy($criteria);
    }

    /**
     * {@inheritdoc}
     *
     * @param array<int, object> $examples
     *
     * @return array<object>
     */
    public function findAllByNaturalId(array $examples): array
    {
        if (empty($examples)) {
            return [];
        }
        $values = [];
        foreach ($examples as $example) {
            $this->checkEntityClassMatch($example);
            $naturalIdValues = $this->metaModel->getNaturalIdValues($example);
            if (null === $naturalIdValues) {
                throw new \InvalidArgumentException('Cannot extract unique constraint from input');
            }
            $values[] = $naturalIdValues;
        }

        // 不能直接使用 Criteria 对象，因为  criteria 对象会被 filterCriteria 进行值转换
        return $this->findAllBy(function ($stmt) use ($values): StatementInterface {
            $naturalIdIndex = $this->metaModel->getNaturalIdIndex();
            if (null !== $naturalIdIndex) {
                $stmt->useIndex($naturalIdIndex);
            }

            return Criteria::create()
                ->matches($values, array_keys($values[0]))
                ->buildStatement($stmt);
        });
    }

    /**
     * {@inheritdoc}
     *
     * @param array<mixed> $ids
     *
     * @return array<mixed>
     */
    public function findAllById(array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        return $this->findAllBy($this->createCriteriaById($ids));
    }

    /**
     * {@inheritdoc}
     *
     * @param array<mixed>|Criteria|callable $criteria
     *
     * @return array<object>
     */
    public function findAllBy($criteria): array
    {
        $stmt = $this->buildQueryStatement($criteria);

        $entities = [];
        foreach ($this->doQuery($stmt)->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $entities[] = $this->metaModel->thaw($row);
            }
        }

        return $entities;
    }

    /**
     * {@inheritdoc}
     *
     * @param array<mixed> $criteria
     */
    public function count($criteria): int
    {
        $stmt = $this->buildQueryStatement($criteria)
            ->select('count(*)')
            ->limit(1)
            ->offset(0)
            ->orderBy([]);

        return (int) $this->doQuery($stmt)->fetchColumn();
    }

    /**
     * {@inheritdoc}
     *
     * @param array<mixed> $criteria
     *
     * @return array<mixed>
     */
    public function query($criteria): array
    {
        return $this->doQuery($this->buildQueryStatement($criteria))
            ->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * {@inheritdoc}
     */
    public function deleteById($id): void
    {
        $this->deleteAllBy($this->metaModel->idToPrimaryKey($id));
    }

    /**
     * {@inheritdoc}
     */
    public function delete($entity): void
    {
        $this->checkEntityClassMatch($entity);

        $uniqueKeys = $this->getUniqueKeyValues($entity);
        if (!isset($uniqueKeys)) {
            throw new \InvalidArgumentException('missing unique key');
        }
        // 同 update()：主键未赋值时按主键删除会退化成 WHERE id = 0
        if ($this->isIdUnset($entity)) {
            throw new \InvalidArgumentException('Primary key of '.get_class($entity).' is not assigned, the entity cannot be deleted');
        }
        $this->deleteAllBy($uniqueKeys);
    }

    /**
     * {@inheritdoc}
     */
    public function deleteFirstBy($criteria): void
    {
        // DELETE ... LIMIT 是 MySQL 方言；pgsql/sqlite 等不支持，
        // 改为查出首行再按主键删除，语义相同（无匹配时不删任何行）
        $driverName = $this->getPdoDriverName();
        if (null !== $driverName && 'mysql' !== $driverName) {
            $stmt = $this->buildQueryStatement($criteria)->limit(1)
                ->offset(0);
            $row = $this->doQuery($stmt)->fetch(\PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                return;
            }
            $idValues = $this->metaModel->getIdValues($this->metaModel->thaw($row));
            if (null === $idValues) {
                throw new \InvalidArgumentException('Cannot locate the row to delete by primary key');
            }
            $this->deleteAllBy($idValues);

            return;
        }

        $stmt = $this->buildStatement(
            $this->queryBuilder->delete($this->getTableName()),
            $criteria
        );
        $stmt->limit(1);
        $this->doExecute($stmt);
    }

    /**
     * {@inheritdoc}
     *
     * @param array<mixed> $ids
     */
    public function deleteAllById(array $ids): void
    {
        if (empty($ids)) {
            return;
        }
        $this->deleteAllBy($this->createCriteriaById($ids));
    }

    /**
     * {@inheritdoc}
     */
    /**
     * @param array<int, object> $entities
     */
    public function deleteAll(array $entities): void
    {
        foreach ($entities as $entity) {
            $this->checkEntityClassMatch($entity);
            // 同 delete()：主键未赋值时按主键删除会退化成 WHERE id = 0
            if ($this->isIdUnset($entity)) {
                throw new \InvalidArgumentException('Primary key of '.get_class($entity).' is not assigned, the entity cannot be deleted');
            }
        }

        $this->deleteAllById(array_map(fn (object $entity): mixed => $this->metaModel->getId($entity), $entities));
    }

    /**
     * {@inheritdoc}
     *
     * @param array<mixed>|Criteria|callable $criteria
     */
    public function deleteAllBy($criteria): void
    {
        $stmt = $this->buildStatement(
            $this->queryBuilder->delete($this->getTableName()),
            $criteria
        );
        $this->doExecute($stmt);
    }

    public function getQueryBuilder(): QueryBuilderInterface
    {
        return $this->queryBuilder;
    }

    public function getMetaModel(): MetaModelInterface
    {
        return $this->metaModel;
    }

    protected function buildQueryStatement(mixed $criteria): StatementInterface
    {
        return $this->buildStatement(
            $this->queryBuilder->from($this->getTableName())
                ->select(...$this->metaModel->getColumnNames()),
            $criteria
        );
    }

    protected function buildInsertStatement(object $entity): StatementInterface
    {
        $this->setCreationTimestamp($entity);
        $this->setUpdateTimestamp($entity);
        $cols = $this->metaModel->freeze($entity);
        $autoIncrementColumn = $this->metaModel->getAutoIncrement();
        if (null !== $autoIncrementColumn
            && array_key_exists($autoIncrementColumn, $cols)
            && $this->isIdUnset($entity)) {
            // 自增列尚未赋值时不能写入声明时的默认值（如 0），否则会占掉数据库生成的值
            unset($cols[$autoIncrementColumn]);
        }

        return $this->queryBuilder->insert($this->getTableName())
            ->cols($cols);
    }

    protected function buildUpdateStatement(object $entity, mixed $condition): StatementInterface
    {
        $this->setUpdateTimestamp($entity);
        $cols = $this->metaModel->freeze($entity);
        $idValues = $this->metaModel->getIdValues($entity);
        if (is_array($idValues)) {
            foreach ($idValues as $idColumnName => $value) {
                unset($cols[$idColumnName]);
            }
        }
        $stmt = $this->queryBuilder->update($this->getTableName())
            ->cols($cols);

        return $this->buildStatement($stmt, $condition);
    }

    protected function buildStatement(StatementInterface $stmt, mixed $condition): StatementInterface
    {
        if ($condition instanceof Criteria) {
            $this->buildStatementByCriteria($stmt, $this->metaModel->filterCriteria($condition));
        } elseif (is_array($condition)) {
            if (empty($condition)) {
                throw new \InvalidArgumentException('Condition cannot be empty');
            }
            $stmt->where($condition);
        } elseif (is_callable($condition)) {
            $stmt = $condition($stmt);
        } else {
            throw new \InvalidArgumentException('Expected primary key, Got '.gettype($condition));
        }

        return $stmt;
    }

    protected function buildStatementByCriteria(StatementInterface $stmt, Criteria $criteria): StatementInterface
    {
        return $criteria->buildStatement($stmt);
    }

    /**
     * @param array<mixed> $ids
     */
    protected function createCriteriaById(array $ids): callable
    {
        if (empty($ids)) {
            throw new \InvalidArgumentException('id list is empty');
        }

        return function (StatementInterface $stmt) use ($ids): StatementInterface {
            $keys = [];
            foreach ($ids as $id) {
                $keys[] = $this->metaModel->idToPrimaryKey($id);
            }
            $firstKey = $keys[0];
            if (1 === count($firstKey)) {
                $column = array_keys($firstKey)[0];
                $stmt->in($column, array_column($keys, $column));
            } else {
                foreach ($keys as $key) {
                    $stmt->orWhere($key);
                }
            }

            return $stmt;
        };
    }

    protected function doExecute(StatementInterface $stmt): void
    {
        $this->setLastStatement($stmt);
        $result = $stmt->execute();
        if (false === $result) {
            throw new ExecutionFailException('execution fail');
        }
    }

    private function setLastStatement(StatementInterface $stmt): void
    {
        if (class_exists(Coroutine::class)) {
            Coroutine::getContext()[self::DB_LAST_STATEMENT] = $stmt;
        } else {
            $this->lastStatement = $stmt;
        }
    }

    public function getLastStatement(): ?StatementInterface
    {
        if (class_exists(Coroutine::class)) {
            $stmt = Coroutine::getContext()[self::DB_LAST_STATEMENT] ?? null;

            return $stmt instanceof StatementInterface ? $stmt : null;
        }

        return $this->lastStatement;
    }

    protected function doQuery(StatementInterface $stmt): StatementInterface
    {
        $this->setLastStatement($stmt);

        return $stmt->query();
    }

    protected function currentTimeString(): string
    {
        return $this->dateTimeFactory->currentTimeString();
    }

    protected function setCreationTimestamp(object $entity): void
    {
        $column = $this->metaModel->getCreationTimestamp();
        if (null !== $column) {
            $value = $this->metaModel->getValue($entity, $column);
            if (!isset($value)) {
                $this->metaModel->setValue($entity, $column, $this->currentTimeString());
            }
        }
    }

    protected function setUpdateTimestamp(object $entity): void
    {
        $column = $this->metaModel->getUpdateTimestamp();
        if (null !== $column) {
            $this->metaModel->setValue($entity, $column, $this->currentTimeString());
        }
    }

    /**
     * @return array<mixed>
     */
    protected function getUniqueKeyValues(object $entity): ?array
    {
        return $this->metaModel->getIdValues($entity)
            ?? $this->metaModel->getNaturalIdValues($entity);
    }

    /**
     * lastInsertId 在批量插入后指向第一条还是最后一条生成的值.
     *
     * MySQL 的 LAST_INSERT_ID() 返回第一条，pgsql/sqlite 等返回最后一条；
     * 拿不到驱动名时按「最后一条」解释（保持原行为）.
     */
    private function lastInsertIdRefersToFirstRow(): bool
    {
        return 'mysql' === $this->getPdoDriverName();
    }

    private function getPdoDriverName(): ?string
    {
        if (!$this->queryBuilder instanceof QueryBuilder) {
            return null;
        }
        $pool = $this->queryBuilder->getConnectionPool();
        $connection = $pool->take();
        try {
            $driverName = $connection->getAttribute(\PDO::ATTR_DRIVER_NAME);
        } finally {
            $pool->release($connection);
        }

        return is_string($driverName) ? $driverName : null;
    }

    /**
     * 按 SQL 方言引用标识符：mysql 用反引号、其余（pgsql/sqlite）用双引号，
     * 拿不到驱动名时原样返回。列名小写时双引号与 pgsql 的未引用标识符等价.
     */
    private function quoteIdentifier(string $name): string
    {
        return match ($this->getPdoDriverName()) {
            'mysql' => '`'.$name.'`',
            null => $name,
            default => '"'.$name.'"',
        };
    }

    protected function getTableName(): string
    {
        return $this->metaModel->getTable();
    }

    /**
     * 实体主键是否尚未赋值.
     *
     * 自增列（#[GeneratedValue]）的属性常写成 `public int $id = 0;`，
     * 此时的 0 是声明时的默认值而不是业务赋值，与 null 一样都表示主键尚未生成，
     * 需要交给数据库自增并把真实值回填到实体上.
     */
    protected function isIdUnset(object $entity): bool
    {
        $id = $this->metaModel->getId($entity);
        if (null === $id) {
            return true;
        }
        $autoIncrementColumn = $this->metaModel->getAutoIncrement();
        if (null === $autoIncrementColumn) {
            return false;
        }
        $property = $this->getAutoIncrementProperty($autoIncrementColumn);
        if (null === $property || !$property->hasDefaultValue()) {
            return false;
        }

        return $id === $property->getDefaultValue();
    }

    /**
     * 获取自增列对应的属性.
     */
    private function getAutoIncrementProperty(string $column): ?MetaModelProperty
    {
        foreach ($this->metaModel->getColumns() as $metaColumn) {
            if ($metaColumn->getName() === $column) {
                return $metaColumn->getProperty();
            }
        }

        return null;
    }

    protected function checkEntityClassMatch(object $entity): void
    {
        if (!$this->metaModel->getEntityClass()->isInstance($entity)) {
            throw new \InvalidArgumentException('Expected entity instance of '.$this->metaModel->getEntityClass()->getName().', got '.get_class($entity));
        }
    }

    /**
     * @param array<int, object> $entities
     */
    protected function buildBatchUpdateStatement(array $entities): StatementInterface
    {
        [$idColumn, $idValues] = $this->extractIdValues($entities);
        $stmt = $this->queryBuilder->update($this->getTableName());
        $fields = [];
        $rows = [];
        $bindValues = [];
        foreach ($entities as $i => $entity) {
            $this->setUpdateTimestamp($entity);
            // 与单条 update()（freeze 默认 ignoreNull=true 跳过 null 列）保持一致：
            // 每行列集合必须齐备，null 值在 CASE 中用 coalesce 保持原值
            $cols = $this->metaModel->freeze($entity, false);
            unset($cols[$idColumn]);
            if (empty($fields)) {
                $fields = array_keys($cols);
            }
            // id 值仅作为 $rows 的内部查找键，按 PHP 数组键转换规则归一化
            $rows[Arrays::toArrayKey($idValues[$i])] = $cols;
        }

        $i = 1;
        $quotedIdColumn = $this->quoteIdentifier($idColumn);
        foreach ($fields as $field) {
            $quotedField = $this->quoteIdentifier($field);
            $caseExp = ["case $quotedIdColumn"];
            foreach ($idValues as $idValue) {
                $v1 = 'i'.($i++);
                $v2 = 'i'.($i++);
                // null 表示实体该属性未赋值，保持列原值，避免批量更新静默清空字段
                $caseExp[] = sprintf('when :%s then coalesce(:%s, %s)', $v1, $v2, $quotedField);
                $bindValues[$v1] = $idValue;
                $bindValues[$v2] = $rows[Arrays::toArrayKey($idValue)][$field] ?? null;
            }
            $stmt->set($field, implode(' ', $caseExp).' end');
        }
        $stmt->bindValues($bindValues);
        $stmt->in($idColumn, $idValues);

        return $stmt;
    }

    /**
     * @param array<int, object> $entities
     *
     * @return array<mixed>
     */
    /**
     * @param array<int, object> $entities
     *
     * @return array{0: string, 1: array<int, mixed>}
     */
    protected function extractIdValues(array $entities): array
    {
        $idValues = [];
        $idColumn = '';
        foreach ($entities as $i => $entity) {
            $this->checkEntityClassMatch($entity);
            $id = $this->metaModel->getId($entity);
            if (!isset($id)) {
                throw new \InvalidArgumentException('entity id should not empty');
            }
            // 同 update()：主键未赋值时批量更新会生成 WHERE id IN (0)
            if ($this->isIdUnset($entity)) {
                throw new \InvalidArgumentException('Primary key of '.get_class($entity).' is not assigned, the entity cannot be updated');
            }
            $idColumns = $this->metaModel->idToPrimaryKey($id);
            if (empty($idColumn)) {
                if (1 !== count($idColumns)) {
                    throw new \InvalidArgumentException('Cannot batch update for primary key that contain multiple columns');
                }
                $idColumn = array_keys($idColumns)[0];
            }
            $idValues[$i] = $idColumns[$idColumn];
        }

        return [$idColumn, $idValues];
    }
}
