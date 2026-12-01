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

interface EntityMapperInterface
{
    /**
     * Converts entity object to database column values.
     *
     * @param bool $ignoreNull true 时属性值为 null 的列不输出（UPDATE 语义：
     *                         未赋值字段不改库）；false 时输出 null 值（INSERT 语义）
     *
     * @return array<mixed>
     */
    public function freeze(object $entity, bool $ignoreNull = true): array;

    /**
     * Converts database column values.
     *
     * @param array<mixed> $columnValues
     */
    public function thaw(array $columnValues): object;

    /**
     * Gets the database column value from entity object.
     *
     * @param object $entity     entity
     * @param string $columnName the database column name
     *
     * @return mixed the database column value
     */
    public function getValue(object $entity, string $columnName): mixed;

    /**
     * Sets the entity property value.
     *
     * @param object $entity
     * @param string $columnName the database column name
     * @param mixed  $value      the column value
     */
    public function setValue(object $entity, string $columnName, mixed $value): void;

    /**
     * Converts id value to database column value.
     *
     * @param mixed $id
     *
     * @return array<mixed>
     */
    public function idToPrimaryKey(mixed $id): array;
}
