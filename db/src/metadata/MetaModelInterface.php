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

interface MetaModelInterface extends EntityMapperInterface
{
    /**
     * Gets the table name.
     */
    public function getTable(): string;

    /**
     * Gets the class.
     *
     * @return \ReflectionClass<object>
     */
    public function getEntityClass(): \ReflectionClass;

    /**
     * Gets the database column names.
     *
     * @return string[]
     */
    public function getColumnNames(): array;

    /**
     * Gets the column objects.
     *
     * @return ColumnInterface[]
     */
    public function getColumns(): array;

    /**
     * Gets the creation timestamp column name.
     */
    public function getCreationTimestamp(): ?string;

    /**
     * Gets the update timestamp column name.
     */
    public function getUpdateTimestamp(): ?string;

    /**
     * Gets the auto increment column name.
     */
    public function getAutoIncrement(): ?string;

    /**
     * Gets the unique key index name.
     */
    public function getNaturalIdIndex(): ?string;

    /**
     * Gets the database column values that annotated with {@see Id} or {@see NaturalId}.
     *
     * @return array<mixed>
     */
    public function getIdValues(object $entity): ?array;

    /**
     * Gets the database column values that annotated with {@see NaturalId}.
     *
     * @return array<mixed>
     */
    public function getNaturalIdValues(object $entity): ?array;

    /**
     * Gets the unique key by join natural id values.
     *
     * @param string $joiner     自然键各列值之间的连接符，默认 "\x01"（不可见分隔符，
     *                           避免与列值内容冲突导致不同实体生成相同键）
     * @param bool   $ignoreCase 是否对最终键做 strtolower
     */
    public function getUniqueKey(object $entity, string $joiner = "\x01", bool $ignoreCase = true): string;

    /**
     * Gets the property value annotated with {@see Id}.
     *
     * @return mixed
     */
    public function getId(object $entity);

    /**
     * Gets the property.
     */
    public function getProperty(string $propertyPath): ?MetaModelProperty;

    /**
     * Filters the criteria.
     */
    public function filterCriteria(Criteria $criteria): Criteria;
}
