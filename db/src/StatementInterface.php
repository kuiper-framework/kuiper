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

/**
 * Interface StatementInterface.
 *
 * 带 @method 注解的方法由实现类透传 Aura\SqlQuery 查询对象。
 *
 * @method $this leftJoin(string $table, string $cond)
 * @method $this bindValues(array<mixed> $bindValues)
 * @method $this set(string $column, mixed $value)
 * @method $this union()
 * @method $this unionAll()
 */
interface StatementInterface
{
    /**
     * 获取最后插入记录的自增 ID.
     */
    public function getLastInsertId(): ?string;

    /**
     * 获取生成的 SQL 语句.
     */
    public function getStatement(): string;

    /**
     * 获取 SQL 绑定参数：键形态取决于占位符——位置占位符（"?"）为整数下标，
     * 命名占位符（":name"）为参数名字符串。按列名 / 参数名检查 Criteria 的
     * 条件绑定值时用 Criteria::getNamedBindValues().
     *
     * @return array<mixed>
     */
    public function getBindValues(): array;

    /**
     * 获取语句创建时间（微秒时间戳），用于慢查询统计.
     */
    public function getStartTime(): float;

    /**
     * Sets table alias.
     *
     * @return static
     */
    public function tableAlias(string $alias);

    /**
     * Sets selected columns.
     *
     * @param mixed ...$columns
     *
     * @return static
     */
    public function select(...$columns);

    /**
     * Sets where statement.
     *
     * @param mixed ...$args
     *
     * @return static
     */
    public function where(mixed $condition, ...$args);

    /**
     * Sets the binding parameter.
     *
     * @return static
     */
    public function bindValue(string $name, mixed $value);

    /**
     * @param string|array|mixed $condition
     * @param array<mixed>       $args
     *
     * @return static
     */
    public function orWhere(mixed $condition, ...$args);

    /**
     * Sets like statement.
     *
     * @return static
     */
    public function like(string $column, string $value);

    /**
     * Sets in statement.
     *
     * @param array<mixed> $values
     *
     * @return static
     */
    public function in(string $column, array $values);

    /**
     * @param array<mixed> $values
     *
     * @return static
     */
    public function orIn(string $column, array $values);

    /**
     * @param array<mixed> $values
     *
     * @return static
     */
    public function notIn(string $column, array $values);

    /**
     * @param array<mixed> $values
     *
     * @return static
     */
    public function orNotIn(string $column, array $values);

    /**
     * @return static
     */
    public function limit(int $limit);

    /**
     * @return static
     */
    public function offset(int $offset);

    /**
     * @param array<mixed> $orderSpec
     *
     * @return static
     */
    public function orderBy(array $orderSpec);

    /**
     * @param array<mixed> $columns
     *
     * @return static
     */
    public function groupBy(array $columns);

    /**
     * @param array<mixed> $values
     *
     * @return static
     */
    public function cols(array $values);

    /**
     * @param array<mixed> $values
     *
     * @return static
     */
    public function addRow(array $values = []);

    /**
     * Executes statement.
     */
    public function execute(): bool;

    /**
     * Executes query statement.
     *
     * @return static
     */
    public function query();

    /**
     * Gets affected rows.
     */
    public function rowCount(): int;

    /**
     * close statement.
     */
    public function close(): void;

    /**
     * Gets the db connection.
     */
    public function withConnection(callable $call): void;

    /**
     * @return mixed
     */
    public function fetch(?int $fetchStyle = null): mixed;

    /**
     * @return int|string|false|null
     */
    public function fetchColumn(int $columnNumber = 0): mixed;

    /**
     * @param int|null $fetchStyle
     *
     * @return array<mixed>
     */
    public function fetchAll(?int $fetchStyle = null): array;
}
