<?php

/** @noinspection PhpUnused */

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

use kuiper\db\criteria\AndClause;
use kuiper\db\criteria\CriteriaClauseInterface;
use kuiper\db\criteria\CriteriaFilterInterface;
use kuiper\db\criteria\ExpressionClause;
use kuiper\db\criteria\LogicClause;
use kuiper\db\criteria\NotClause;
use kuiper\db\criteria\OrClause;
use kuiper\db\criteria\RawClause;
use kuiper\db\criteria\Sort;
use kuiper\helper\Arrays;
use Webmozart\Assert\Assert;

class Criteria
{
    public const OPERATOR_EQUAL = '=';

    public const OPERATOR_IN = 'IN';

    public const OPERATOR_NOT_IN = 'NOT IN';

    public const OPERATOR_LIKE = 'LIKE';

    public const OPERATOR_NOT_LIKE = 'NOT LIKE';

    /**
     * @var string[]
     */
    private array $columns = [];

    private ?CriteriaClauseInterface $clause = null;

    private ?int $limit = null;

    private ?int $offset = null;

    /**
     * @var array<mixed>
     */
    private array $orderBy = [];

    /**
     * @var array<mixed>
     */
    private array $groupBy = [];

    /**
     * @var array<mixed>
     */
    private array $bindValues = [];

    final private function __construct()
    {
    }

    /**
     * @param array<mixed> $conditions
     */
    public static function create(array $conditions = []): self
    {
        $criteria = new static();
        foreach ($conditions as $name => $value) {
            $criteria->where($name, $value);
        }

        return $criteria;
    }

    /**
     * @param string ...$columns
     */
    public function select(...$columns): self
    {
        $this->columns = $columns;

        return $this;
    }

    public function limit(int $limit, ?int $offset = null): self
    {
        Assert::greaterThan($limit, 0, "limit should greater then 0, got $limit");
        $this->limit = $limit;
        if (isset($offset)) {
            $this->offset = $offset;
        }

        return $this;
    }

    public function offset(int $offset): self
    {
        $this->offset = $offset;

        return $this;
    }

    public function where(string $column, mixed $value, string $op = self::OPERATOR_EQUAL): self
    {
        if (self::OPERATOR_EQUAL === $op) {
            $this->bindValues[$column] = $value;
        }

        return $this->merge(new ExpressionClause($column, $op, $value));
    }

    /**
     * @param mixed ...$bindValues
     */
    public function expression(string $expression, ...$bindValues): self
    {
        return $this->merge(new RawClause($expression, $bindValues));
    }

    public function like(string $column, mixed $value): self
    {
        return $this->where($column, $value, self::OPERATOR_LIKE);
    }

    public function notLike(string $column, mixed $value): self
    {
        return $this->where($column, $value, self::OPERATOR_NOT_LIKE);
    }

    /**
     * @param array<mixed> $value
     */
    public function in(string $column, array $value): self
    {
        if (empty($value)) {
            throw new \InvalidArgumentException('value expected not empty');
        }

        return $this->where($column, $value, self::OPERATOR_IN);
    }

    /**
     * @param array<mixed> $value
     */
    public function notIn(string $column, array $value): self
    {
        if (empty($value)) {
            throw new \InvalidArgumentException('value expected not empty');
        }

        return $this->where($column, $value, self::OPERATOR_NOT_IN);
    }

    public function orWhere(string $column, mixed $value, string $op = self::OPERATOR_EQUAL): self
    {
        return $this->merge(new ExpressionClause($column, $op, $value), false);
    }

    public function or(Criteria $criteria): self
    {
        if (null !== $criteria->getClause()) {
            $this->merge($criteria->getClause(), false);
        }

        return $this;
    }

    public function and(Criteria $criteria): self
    {
        $clause = $criteria->getClause();
        if (null !== $clause) {
            $this->merge($clause);
        }

        return $this;
    }

    public function not(Criteria $criteria): self
    {
        $clause = $criteria->getClause();
        if (null !== $clause) {
            $this->merge(new NotClause($clause));
        }

        return $this;
    }

    /**
     * @param array<mixed>                            $columns
     * @param array<int|string, array<string, mixed>> $naturalIds
     * @param array<int, string>                      $columns
     */
    public function matches(array $naturalIds, array $columns): self
    {
        if (empty($naturalIds) || empty($columns)) {
            return $this;
        }
        if (1 === count($columns)) {
            return $this->in($columns[0], Arrays::pull($naturalIds, $columns[0]));
        }
        foreach ($columns as $column) {
            foreach ($naturalIds as $naturalId) {
                $value = $naturalId[$column] ?? null;
                if (!isset($value)) {
                    throw new \InvalidArgumentException("$column is required");
                }
                if (!is_scalar($value)) {
                    throw new \InvalidArgumentException("Support only scalar type, $column is ".get_debug_type($value));
                }
            }
        }

        return $this->matchesInternal($naturalIds, $columns);
    }

    /**
     * @param array<int|string, array<string, mixed>> $naturalIds
     * @param array<int, string>                      $columns
     */
    private function matchesInternal(array $naturalIds, array $columns): self
    {
        $groupCounts = [];
        foreach ($columns as $column) {
            $values = [];
            foreach ($naturalIds as $naturalId) {
                // 键值只用于统计去重个数，按 PHP 数组键转换规则归一化
                $values[Arrays::toArrayKey($naturalId[$column])] = true;
            }
            $groupCounts[$column] = count($values);
        }
        asort($groupCounts);
        $columns = array_keys($groupCounts);
        $column = array_shift($columns);
        if (null === $column) {
            return $this;
        }
        $match = self::create();
        foreach (Arrays::groupBy($naturalIds, $column) as $columnValue => $group) {
            // $columnValue type may change to int, should use original value
            $criteria = self::create([$column => $group[0][$column]]);
            if (1 === count($columns)) {
                if (1 === count($group)) {
                    $criteria->where($columns[0], $group[0][$columns[0]]);
                } else {
                    $criteria->in($columns[0], Arrays::pull($group, $columns[0]));
                }
            } else {
                $criteria->and(self::create()->matchesInternal($group, $columns));
            }
            $subClause = $criteria->getClause();
            if (null !== $subClause) {
                $match->merge($subClause, false);
            }
        }

        $clause = $match->getClause();

        return null !== $clause ? $this->merge($clause) : $this;
    }

    private function merge(CriteriaClauseInterface $clause, bool $and = true): self
    {
        if (null !== $this->clause) {
            $this->clause = $and ? new AndClause($this->clause, $clause)
                : new OrClause($this->clause, $clause);
        } else {
            $this->clause = $clause;
        }

        return $this;
    }

    /**
     * 排序，支持两种形态并存：.
     *
     * - 列表形态：元素为 Sort 实例，如 `[Sort::descend('id')]`
     * - 键值对形态：键为列名，值为方向，如 `['id' => Sort::DESC]`
     *   （方向可以是 `'ASC'` / `'DESC'` 字符串或 Sort 实例；非法方向立即抛异常）
     *
     * 键值对形态在调用时归一化为 Sort 实例，与列表形态的存储形态保持一致。
     *
     * @param array<mixed> $columns
     */
    public function orderBy(array $columns): self
    {
        $orderBy = [];
        foreach ($columns as $column => $direction) {
            if (is_int($column)) {
                // 列表形态：元素必须是 Sort 实例，非法元素留给 buildStatement() 统一报错
                $orderBy[] = $direction;
                continue;
            }
            $orderBy[] = self::createSort($column, $direction);
        }
        $this->orderBy = $orderBy;

        return $this;
    }

    /**
     * 键值对形态的排序项：列名 + 方向.
     *
     * 方向必须落在 Sort 的白名单内（ASC / DESC），不能因为新形态绕过校验。
     */
    private static function createSort(string $column, mixed $direction): Sort
    {
        if ($direction instanceof Sort) {
            // 取实例的方向，列名以键为准
            return Sort::of($column, $direction->getDirection());
        }
        if (!is_string($direction)) {
            throw new \InvalidArgumentException(sprintf('Invalid sort direction for column "%s", expected "%s" or "%s", %s given', $column, Sort::ASC, Sort::DESC, get_debug_type($direction)));
        }

        return Sort::of($column, $direction);
    }

    /**
     * @param array<mixed> $columns
     */
    public function groupBy(array $columns): self
    {
        $this->groupBy = $columns;

        return $this;
    }

    /**
     * @return string[]
     */
    public function getColumns(): array
    {
        return $this->columns;
    }

    public function getClause(): ?CriteriaClauseInterface
    {
        return $this->clause;
    }

    public function getLimit(): ?int
    {
        return $this->limit;
    }

    public function getOffset(): ?int
    {
        return $this->offset;
    }

    /**
     * @return array<mixed>
     */
    public function getOrderBy(): array
    {
        return $this->orderBy;
    }

    /**
     * @return array<mixed>
     */
    public function getGroupBy(): array
    {
        return $this->groupBy;
    }

    /**
     * @return array<mixed>
     */
    public function getBindValues(): array
    {
        return $this->bindValues;
    }

    /**
     * 按列名 / 参数名键控的绑定值。
     *
     * 与 getBindValues() 的区别：后者只收录等值条件（键为列名），本方法覆盖条件树里
     * 全部具名条件——where() / like() / in() 等的值都按列名收录，IN / NOT IN 的值以
     * 数组整体作为该键的值。expression() 的原生表达式按位置占位符绑定，没有列名，
     * 不收录；同一列名出现多次时保留首次。
     *
     * @return array<string, mixed>
     */
    public function getNamedBindValues(): array
    {
        $bindValues = [];
        if (null !== $this->clause) {
            self::collectNamedBindValues($this->clause, $bindValues);
        }

        return $bindValues;
    }

    /**
     * @return array<mixed>
     */
    public function getQuery(): array
    {
        if (null === $this->clause) {
            return ['1=1'];
        }

        return $this->buildQuery($this->clause);
    }

    /**
     * 过滤查询条件
     * $callback 接受三个参数 function($column, $value, $operator), 也必须返回这三个参数构成的数组。
     *
     * @param CriteriaFilterInterface|callable $filter the callback
     *
     * @return Criteria
     */
    public function filter(CriteriaFilterInterface|callable $filter): self
    {
        $copy = clone $this;
        if (null !== $copy->clause) {
            $copy->clause = $this->filterClause($copy->clause, $filter);
        }

        return $copy;
    }

    /**
     * @param array<mixed> $columnAlias
     */
    public function alias(array $columnAlias): self
    {
        $copy = clone $this;

        if (!empty($this->columns)) {
            $aliased = [];
            foreach ($this->columns as $column) {
                if (!is_string($column)) {
                    continue;
                }
                $alias = $columnAlias[$column] ?? $column;
                $aliased[] = is_string($alias) ? $alias : $column;
            }
            $copy->columns = $aliased;
        }

        if (!empty($this->groupBy)) {
            $copy->groupBy = array_map(static function (mixed $column) use ($columnAlias): mixed {
                return is_string($column) ? ($columnAlias[$column] ?? $column) : $column;
            }, $this->groupBy);
        }

        if (!empty($this->orderBy)) {
            $copy->orderBy = array_map(static function (mixed $sort) use ($columnAlias): mixed {
                if (!$sort instanceof Sort) {
                    return $sort;
                }
                $alias = $columnAlias[$sort->getColumn()] ?? null;

                return is_string($alias) ? Sort::of($alias, $sort->getDirection()) : $sort;
            }, $this->orderBy);
        }

        if (!empty($this->bindValues)) {
            $copy->bindValues = [];
            foreach ($this->bindValues as $name => $value) {
                $copy->bindValues[Arrays::toArrayKey($columnAlias[$name] ?? $name)] = $value;
            }
        }

        return $copy;
    }

    public function buildStatement(StatementInterface $stmt): StatementInterface
    {
        $stmt->where(...$this->getQuery());
        if (!empty($this->columns)) {
            $stmt->select(...$this->getColumns());
        }
        $limit = $this->getLimit();
        if (null !== $limit) {
            $stmt->limit($limit);
            $offset = $this->getOffset();
            if (null !== $offset) {
                $stmt->offset($offset);
            }
        }
        if (!empty($this->orderBy)) {
            $stmt->orderBy(array_map(static function (mixed $sort): string {
                // 非 Sort 元素静默变空串会生成 `ORDER BY ,`，显式拒绝
                if (!$sort instanceof Sort) {
                    throw new \InvalidArgumentException('orderBy expects Sort instances, got '.get_debug_type($sort));
                }

                return (string) $sort;
            }, $this->getOrderBy()));
        }
        if (!empty($this->groupBy)) {
            $stmt->groupBy($this->getGroupBy());
        }

        return $stmt;
    }

    /**
     * 递归收集条件树里的具名绑定值（列名 => 值）.
     *
     * @param array<string, mixed> $bindValues
     */
    private static function collectNamedBindValues(CriteriaClauseInterface $clause, array &$bindValues): void
    {
        if ($clause instanceof LogicClause) {
            self::collectNamedBindValues($clause->getLeft(), $bindValues);
            self::collectNamedBindValues($clause->getRight(), $bindValues);

            return;
        }
        if ($clause instanceof ExpressionClause) {
            $column = $clause->getColumn();
            // 同名列保留首次出现的值
            if (!array_key_exists($column, $bindValues)) {
                $bindValues[$column] = $clause->getValue();
            }

            return;
        }
        if ($clause instanceof NotClause) {
            self::collectNamedBindValues($clause->getClause(), $bindValues);
        }
        // RawClause 的绑定值按位置占位符绑定，没有列名，不收录
    }

    /**
     * @return array<mixed>
     */
    private function buildQuery(CriteriaClauseInterface $clause): array
    {
        if ($clause instanceof LogicClause) {
            $left = $this->buildQuery($clause->getLeft());
            $right = $this->buildQuery($clause->getRight());
            $stmtLeft = array_shift($left);
            $stmtRight = array_shift($right);
            $bindValues = array_merge($left, $right);
            $op = $clause->getOperator();
            $stmt = sprintf(
                '(%s) %s (%s)',
                is_scalar($stmtLeft) ? (string) $stmtLeft : '',
                $op,
                is_scalar($stmtRight) ? (string) $stmtRight : ''
            );
            array_unshift($bindValues, $stmt);

            return $bindValues;
        }
        if ($clause instanceof ExpressionClause) {
            $column = $clause->getColumn();
            if (is_array($clause->getValue())) {
                if (!in_array($clause->getOperator(), [self::OPERATOR_IN, self::OPERATOR_NOT_IN], true)) {
                    throw new \InvalidArgumentException($clause->getOperator().' does not support array value');
                }
                $stmt = sprintf(
                    '%s %s (%s)',
                    $column,
                    self::OPERATOR_NOT_IN === $clause->getOperator() ? self::OPERATOR_NOT_IN : self::OPERATOR_IN,
                    implode(',', array_fill(0, count($clause->getValue()), '?'))
                );

                return array_merge([$stmt], $clause->getValue());
            }

            $stmt = sprintf('%s %s ?', $column, $clause->getOperator());

            return [$stmt, $clause->getValue()];
        }
        if ($clause instanceof NotClause) {
            $stmt = $this->buildQuery($clause->getClause());
            $sql = array_shift($stmt);

            // 保留子句的全部绑定值（And/Or 分支返回 [sql, v1, v2, ...]），否则占位符与绑定数不匹配
            return array_merge([sprintf('!(%s)', is_scalar($sql) ? (string) $sql : '')], $stmt);
        }
        if ($clause instanceof RawClause) {
            return array_merge([$clause->getExpression()], $clause->getBindValues());
        }
        throw new \InvalidArgumentException('unknown conditions type '.get_class($clause));
    }

    private function filterClause(CriteriaClauseInterface $clause, CriteriaFilterInterface|callable $callback): CriteriaClauseInterface
    {
        if ($clause instanceof LogicClause) {
            $class = get_class($clause);

            return new $class(
                $this->filterClause($clause->getLeft(), $callback),
                $this->filterClause($clause->getRight(), $callback)
            );
        }

        if ($clause instanceof ExpressionClause) {
            if ($callback instanceof CriteriaFilterInterface) {
                return $callback->filter($clause);
            }

            $ret = $callback($clause);
            if ($ret instanceof CriteriaClauseInterface) {
                return $ret;
            }
            throw new \InvalidArgumentException('invalid filter callback return value');
        }

        if ($clause instanceof NotClause) {
            return new NotClause($this->filterClause($clause->getClause(), $callback));
        }

        if ($clause instanceof RawClause) {
            return $clause;
        }
        throw new \InvalidArgumentException('unknown conditions type '.get_class($clause));
    }
}
