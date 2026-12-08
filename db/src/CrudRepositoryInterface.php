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

use kuiper\db\attribute\NaturalId;
use kuiper\db\metadata\MetaModelInterface;

interface CrudRepositoryInterface
{
    /**
     * Inserts the entity.
     *
     * @param object $entity
     *
     * @return object the entity
     */
    public function insert(object $entity): object;

    /**
     * Batch insert entities.
     *
     * @param array<int, object> $entities
     *
     * @return array<object>
     */
    public function batchInsert(array $entities): array;

    /**
     * Updates the entity.
     *
     * @param object $entity
     *
     * @return object the entity
     */
    public function update(object $entity): object;

    /**
     * Batch update entities.
     *
     * 与 {@see update()} 一致：实体属性值为 null（或 typed property 未赋值）时
     * 该列保持数据库原值，不会被写入 NULL。需要把列置为 NULL 时请使用
     * {@see updateBy()} 或自定义 SQL。
     *
     * @param array<int, object> $entities
     *
     * @return array<object>
     */
    public function batchUpdate(array $entities): array;

    /**
     * Saves the entity.
     *
     * @param object $entity
     *
     * @return object the entity
     */
    public function save(object $entity): object;

    /**
     * Batch save entities.
     *
     * @param array<int, object> $entities
     *
     * @return array<object>
     */
    public function batchSave(array $entities): array;

    /**
     * Update by criteria.
     *
     * @param array|Criteria|callable $criteria
     * @param array|callable          $update
     * @param array<mixed>            $update
     * @param array<mixed>            $criteria
     */
    public function updateBy(mixed $criteria, array|callable $update): void;

    /**
     * Update the entity located by fields annotated with @{@see NaturalId}.
     *
     * 与 {@see update()} 的分工：update() 优先按主键定位，主键仍是声明默认值
     * 时抛异常（防止 WHERE id = 0 误更新）；本方法**始终按 #[NaturalId]
     * 唯一键定位，不做主键卫语句检查**——适合「仅含唯一键的实体更新」
     * （如事件处理器按业务标识回写）或主键未赋值的更新场景。
     *
     * 需要把唯一键的值本身从 A 改成 B 时，用 {@see updateBy()}：
     * 以旧值作定位条件、新值进更新列。
     *
     * @param object $entity
     *
     * @return int 受影响的行数；0 表示唯一键没有命中任何行（{@see update()}
     *             不返回行数，静默 0 行更新需要感知时用本方法）
     */
    public function updateByNaturalId(object $entity): int;

    /**
     * Finds the entity by id.
     *
     * @param mixed $id
     *
     * @return object|null the entity
     */
    public function findById(mixed $id): ?object;

    /**
     * Returns whether an entity with the given id exists.
     *
     * @param mixed $id
     */
    public function existsById(mixed $id): bool;

    /**
     * Finds the entity.
     *
     * @param array|callable|Criteria $criteria
     * @param array<mixed>            $criteria
     *
     * @return object|null the entity
     */
    public function findFirstBy(mixed $criteria): ?object;

    /**
     * Find the entity by fields annotated with @{@see NaturalId}.
     *
     * @param object $example
     *
     * @return object|null the entity
     */
    public function findByNaturalId(object $example): ?object;

    /**
     * Find all entities by fields annotated with @{@see NaturalId}.
     *
     * @param array<int, object> $examples
     *
     * @return object[] the entity
     */
    public function findAllByNaturalId(array $examples): array;

    /**
     * Returns all instances of the type with the given IDs.
     *
     * @param array<mixed> $ids
     *
     * @return array<mixed>
     */
    public function findAllById(array $ids): array;

    /**
     * Returns all entities match the criteria.
     *
     * @param array<mixed>|callable|Criteria $criteria
     *
     * @return array<object>
     */
    public function findAllBy(mixed $criteria): array;

    /**
     * Query with the given criteria.
     *
     * @param array|callable|Criteria $criteria
     * @param array<mixed>            $criteria
     *
     * @return array<mixed>
     */
    public function query(mixed $criteria): array;

    /**
     * Returns row count match the criteria.
     *
     * @param array|callable|Criteria $criteria
     * @param array<mixed>            $criteria
     */
    public function count(mixed $criteria): int;

    /**
     * Finds the entity by id.
     *
     * @param mixed $id
     */
    public function deleteById(mixed $id): void;

    /**
     * Deletes the entity.
     *
     * @param object $entity
     */
    public function delete(object $entity): void;

    /**
     * Delete first entity matches criteria.
     *
     * @param Criteria|callable $criteria
     */
    public function deleteFirstBy(mixed $criteria): void;

    /**
     * Delete all entity by id.
     *
     * @param array<mixed> $ids
     */
    public function deleteAllById(array $ids): void;

    /**
     * Deletes all entities.
     *
     * @param array<int, object> $entities
     *
     * @return void
     */
    public function deleteAll(array $entities): void;

    /**
     * Delete all matched.
     *
     * @param array<mixed>|Criteria|callable $criteria
     */
    public function deleteAllBy(mixed $criteria): void;

    public function getQueryBuilder(): QueryBuilderInterface;

    public function getMetaModel(): MetaModelInterface;
}
