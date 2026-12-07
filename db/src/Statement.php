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

use Aura\SqlQuery\Common\DeleteInterface;
use Aura\SqlQuery\Common\Insert;
use Aura\SqlQuery\Common\InsertInterface;
use Aura\SqlQuery\Common\Select;
use Aura\SqlQuery\Common\SelectInterface;
use Aura\SqlQuery\Common\Update;
use Aura\SqlQuery\Common\UpdateInterface;
use Aura\SqlQuery\Common\WhereInterface;
use Aura\SqlQuery\QueryInterface;
use kuiper\db\constants\ErrorCode;
use kuiper\db\event\StatementQueriedEvent;
use kuiper\db\exception\ExecutionFailException;
use kuiper\db\exception\PdoExceptionTranslator;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Interface StatementInterface.
 *
 * @method $this leftJoin(string $table, string $cond)
 * @method $this bindValues(array<mixed> $bindValues)
 * @method $this union()
 * @method $this unionAll()
 */
class Statement implements StatementInterface
{
    private const OPERATOR_OR = 'OR';
    private const OPERATOR_AND = 'AND';

    /**
     * 位置占位符改写为命名占位符时使用的前缀.
     */
    private const POSITIONAL_PLACEHOLDER_PREFIX = 'kuiper_kw';

    /**
     * set() 的标量值改走绑定层时生成的占位符前缀.
     *
     * 与 POSITIONAL_PLACEHOLDER_PREFIX 保持不同形态，避免与位置占位符改写
     * 生成的名字（kuiper_kw0、kuiper_kw1 …）互相覆盖.
     */
    private const SET_PLACEHOLDER_PREFIX = 'kuiper_kw_set_';

    private float $startTime;

    private ?\PDOStatement $pdoStatement = null;

    private ?string $table = null;

    private ?string $tableAlias = null;

    private ?string $lastInsertId = null;

    /**
     * 下一个位置绑定值的全局序号。
     *
     * Aura 把标量绑定值按绑定数组的键（每次 where() 调用从 0 起）保存，
     * 多次 where()/in() 调用的键会互相覆盖；这里为每个 "?" 占位符分配
     * 跨调用递增的全局序号，保证绑定值与 "?" 在最终 SQL 中的出现顺序一一对应。
     */
    private int $positionalBindIndex = 0;

    /**
     * set() 的标量值转成绑定值时使用的占位符序号.
     */
    private int $setBindIndex = 0;

    public function __construct(
        private readonly ConnectionPoolInterface $pool,
        private readonly QueryInterface $query,
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {
        $this->startTime = microtime(true);
    }

    public function __destruct()
    {
        $this->close();
    }

    public function __toString(): string
    {
        return $this->getStatement();
    }

    public function getStartTime(): float
    {
        return $this->startTime;
    }

    /**
     * @return string|null
     */
    public function getLastInsertId(): ?string
    {
        return $this->lastInsertId;
    }

    protected function getQuery(): QueryInterface
    {
        return $this->query;
    }

    /**
     * @return EventDispatcherInterface
     */
    public function getEventDispatcher(): EventDispatcherInterface
    {
        return $this->eventDispatcher;
    }

    public function close(): void
    {
        if (null !== $this->pdoStatement) {
            $this->requirePdoStatement()->closeCursor();
            $this->pdoStatement = null;
        }
        // 不能 unset：typed property 未初始化后再访问会抛 Error，
        // 契约要求 close 后 getLastInsertId() 仍返回 null
        $this->lastInsertId = null;
    }

    public function withConnection(callable $call): void
    {
        $conn = $this->pool->take();
        try {
            $call($conn);
        } finally {
            $this->pool->release($conn);
        }
    }

    public function table(string $table): static
    {
        $this->table = $table;
        if ($this->query instanceof SelectInterface || $this->query instanceof DeleteInterface) {
            $this->query->from($table.(null !== $this->tableAlias ? ' as '.$this->tableAlias : ''));
        } elseif ($this->query instanceof UpdateInterface) {
            $this->query->table($table);
        } elseif ($this->query instanceof InsertInterface) {
            $this->query->into($table);
        } else {
            throw new \InvalidArgumentException('unknown query type '.get_class($this->query));
        }

        return $this;
    }

    protected function getTableName(): string
    {
        if (null === $this->table) {
            throw new \InvalidArgumentException('table is not set');
        }

        return $this->table;
    }

    public function useIndex(string $indexName): static
    {
        $query = $this->query;
        if (!$query instanceof SelectInterface) {
            throw new \InvalidArgumentException('Cannot not call use index for '.get_class($query));
        }
        /** @var Select $query */
        $query->resetTables();
        $query->fromRaw($this->getTableName().(null !== $this->tableAlias ? ' as '.$this->tableAlias : '')
            ." use index ($indexName)");

        return $this;
    }

    protected function setTableAlias(string $tableAlias): void
    {
        $this->tableAlias = $tableAlias;
    }

    public function tableAlias(string $alias): static
    {
        /** @var Select $query */
        $query = $this->query;
        $query->resetTables();
        $this->tableAlias = $alias;
        $this->table($this->getTableName());

        return $this;
    }

    /**
     * {@inheritdoc}
     *
     * @param mixed ...$columns
     */
    public function select(...$columns): static
    {
        /** @var Select $query */
        $query = $this->query;
        $query->resetCols();
        // aura/sqlquery 7.x 把 cols() 的元素类型收窄为 string（会抛 TypeError）；
        // 3.x 不抛错但会把非字符串列名原样拼进 SQL（生成残缺查询），这里统一转成字符串
        $cols = [];
        foreach ($columns as $key => $column) {
            $cols[$key] = self::normalizeColumnName($column);
        }
        $query->cols($cols);

        return $this;
    }

    /**
     * {@inheritdoc}
     *
     * @param mixed ...$args
     */
    public function where(mixed $condition, ...$args): static
    {
        if (is_string($condition)) {
            $query = $this->query;
            // $args 元素是 bind 值；兼容单个标量 bind 的旧调用（where($cond, $value)）
            [$condition, $bind] = $this->expandPositionalBinds($condition, $this->extractBind($args));
            /** @var WhereInterface $query */
            $query->where($condition, $bind); // @phpstan-ignore varTag.nativeType
        } elseif (is_array($condition)) {
            $this->addWhere($condition);
        } else {
            throw new \InvalidArgumentException('Expected array or string, got '.gettype($condition));
        }

        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function bindValue(string $name, mixed $value): static
    {
        $this->query->bindValue($name, $value);

        return $this;
    }

    /**
     * 设置 UPDATE/INSERT 的列值.
     *
     * aura/sqlquery 的 set() 与 cols() 语义不同：cols() 的值走 aura 的绑定层
     * （占位符 + bindValues，执行期由 PDO 绑定），而 set() 的值会直接内联进
     * SQL（不转义、不绑定）。aura 7.x 又把 set() 的值参数收窄为 ?string
     * （3.x 接受 mixed），标量值在 7.x 下直接抛 TypeError。
     *
     * 因此标量值在这里改走 kuiper 自己的绑定层：生成唯一命名占位符交给
     * aura，原值在执行期绑定，语义不依赖 aura 承载，两版 aura 行为一致，
     * 且值不再内联进 SQL。字符串保持表达式语义原样传递（命名占位符、SQL
     * 表达式、NULL 字面量）。
     *
     * @warning 安全警告：字符串按 SQL 表达式内联，禁止传入用户输入.
     *
     *   字符串值走的是 aura 的 setCol()，原样拼进 SQL——既不转义也不绑定。
     *   set('name', 'abc') 生成的是 `SET "name" = abc`（`abc` 被数据库当作
     *   列名解析，不是字符串字面量）；set('name', $userInput) 生成的是
     *   `SET "name" = <用户输入原样>`，用户输入含引号或 SQL 片段时即构成
     *   SQL 注入。本方法从 v0.8 到 v0.9 的字符串分支行为**完全一致**，
     *   从未提供过绑定语义。
     *
     *   需要传值请用标量类型（int / float / bool / null / DateTimeInterface，
     *   它们走绑定层）或 cols()（始终走 aura 的绑定层）。
     */
    public function set(string $column, mixed $value): static
    {
        $query = $this->query;
        if (!$query instanceof Update && !$query instanceof Insert) {
            throw new \InvalidArgumentException('set is not supported for '.get_class($query));
        }
        if (is_string($value)) {
            $query->set($column, $value);

            return $this;
        }
        if (null !== $value && !is_scalar($value) && !$value instanceof \DateTimeInterface) {
            throw new \InvalidArgumentException(sprintf('Value must be a scalar, null or DateTimeInterface, got %s', get_debug_type($value)));
        }
        // 占位符名与位置占位符改写（kuiper_kwN）形态不同，不会互相覆盖
        $placeholder = self::SET_PLACEHOLDER_PREFIX.($this->setBindIndex++);
        $query->set($column, ':'.$placeholder);
        $query->bindValue($placeholder, $value);

        return $this;
    }

    /**
     * {@inheritdoc}
     *
     * @param mixed ...$args
     */
    public function orWhere(mixed $condition, ...$args): static
    {
        if (is_string($condition)) {
            $query = $this->query;
            [$condition, $bind] = $this->expandPositionalBinds($condition, $this->extractBind($args));
            /** @var WhereInterface $query */
            $query->orWhere($condition, $bind); // @phpstan-ignore varTag.nativeType
        } elseif (is_array($condition)) {
            $this->addWhere($condition, self::OPERATOR_OR);
        } else {
            throw new \InvalidArgumentException('Expected array or string, got '.gettype($condition));
        }

        return $this;
    }

    /**
     * 归一化 where()/orWhere() 的绑定参数。
     *
     * 兼容两种调用方式：`where($cond, ['name' => $v])` 为命名绑定，
     * `where($cond, $v1, $v2, ...)` 为标量可变参数，按序绑定到 "?" 占位符。
     *
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    private function extractBind(array $args): array
    {
        if ([] === $args) {
            return [];
        }

        $first = $args[0] ?? null;

        return is_array($first) ? $first : $args;
    }

    /**
     * 为 "?" 占位符的绑定值分配全局序号，并展开数组绑定值（IN 子句）。
     *
     * Aura 按绑定数组的键保存标量绑定值，多次 where() 调用的键会互相覆盖；
     * 数组绑定值则按本次调用内的序号替换 "?"，多条件时同样错位。
     * 这里改为按 Statement 内递增的全局序号保存，数组值展开为多个标量，
     * 与 "?" 在最终 SQL 中的出现顺序保持一致。
     *
     * @param array<mixed> $bind
     *
     * @return array{0: string, 1: array<mixed>} 条件串与全局序号化的绑定值
     */
    private function expandPositionalBinds(string $condition, array $bind): array
    {
        $expanded = [];
        foreach ($bind as $key => $value) {
            if (is_int($key)) {
                if (is_array($value)) {
                    // 数组绑定值对应 IN 子句，一个 "?" 展开为多个占位符
                    foreach ($value as $item) {
                        $expanded[$this->positionalBindIndex++] = $item;
                    }
                } else {
                    $expanded[$this->positionalBindIndex++] = $value;
                }
            } else {
                // 字符串键是命名绑定，原样保留
                $expanded[$key] = $value;
            }
        }

        return [$condition, $expanded];
    }

    /**
     * {@inheritdoc}
     */
    public function like(string $column, string $value): static
    {
        return $this->where($column.' LIKE ?', [$value]);
    }

    /**
     * {@inheritdoc}
     *
     * @param array<mixed> $values
     */
    public function in(string $column, array $values): static
    {
        return $this->addInWhere($column, $values);
    }

    /**
     * {@inheritdoc}
     *
     * @param array<mixed> $values
     */
    public function orIn(string $column, array $values): static
    {
        return $this->addInWhere($column, $values, self::OPERATOR_OR);
    }

    /**
     * {@inheritdoc}
     *
     * @param array<mixed> $values
     */
    public function notIn(string $column, array $values): static
    {
        return $this->addInWhere($column, $values, self::OPERATOR_AND, 'not IN');
    }

    /**
     * {@inheritdoc}
     *
     * @param array<mixed> $values
     */
    public function orNotIn(string $column, array $values): static
    {
        return $this->addInWhere($column, $values, self::OPERATOR_OR, 'not IN');
    }

    /**
     * 把列名规范化为字符串.
     *
     * aura/sqlquery 7.x 把 cols()/groupBy() 的元素类型收窄为 string，
     * 3.x 不抛错但会把非字符串列名原样拼进 SQL（可能生成残缺查询）；
     * 这里统一显式转换，使同一份代码在两个 aura 版本下都能工作。
     */
    private static function normalizeColumnName(mixed $column): string
    {
        if (is_string($column)) {
            return $column;
        }
        if (is_int($column) || is_float($column)) {
            return (string) $column;
        }
        if (is_bool($column)) {
            return $column ? '1' : '0';
        }
        if ($column instanceof \Stringable) {
            return (string) $column;
        }

        throw new \InvalidArgumentException(sprintf('Column name must be a string, got %s', get_debug_type($column)));
    }

    /**
     * {@inheritdoc}
     *
     * @param array<mixed> $values
     */
    public function cols(array $values): static
    {
        /** @var Insert|Update $query */
        $query = $this->query;
        $query->cols($values);

        return $this;
    }

    /**
     * {@inheritdoc}
     *
     * @param array<mixed> $values
     */
    public function addRow(array $values = []): static
    {
        /** @var Insert $query */
        $query = $this->query;
        $query->addRow($values);

        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function limit(int $limit): static
    {
        /** @var Select $query */
        $query = $this->query;
        $query->limit($limit);

        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function offset(int $offset): static
    {
        // Insert/Delete 语句不支持分页，静默忽略会让调用方拿到未偏移的结果集
        if (!method_exists($this->query, 'offset')) {
            throw new \LogicException('offset is not supported for '.get_class($this->query));
        }
        $this->query->offset($offset);

        return $this;
    }

    /**
     * {@inheritdoc}
     *
     * @param array<mixed> $orderSpec
     */
    /**
     * @param array<string, string> $orderSpec 列名 => 方向（ASC/DESC）映射或扁平字符串列表
     */
    public function orderBy(array $orderSpec): static
    {
        /** @var Select $query */
        $query = $this->query;
        if (empty($orderSpec)) {
            $query->resetOrderBy();
        } else {
            // Aura 期望扁平的「列 方向」字符串（如 'created_at DESC'）；
            // 这里兼容 ['created_at' => 'DESC'] 的映射写法
            $columns = [];
            foreach ($orderSpec as $column => $direction) {
                $columns[] = is_int($column)
                    ? (string) $direction
                    : $column.' '.strtoupper((string) $direction);
            }
            $query->orderBy($columns);
        }

        return $this;
    }

    /**
     * {@inheritdoc}
     *
     * @param array<mixed> $columns
     */
    public function groupBy(array $columns): static
    {
        /** @var Select $query */
        $query = $this->query;
        if (empty($columns)) {
            $query->resetGroupBy();
        } else {
            // aura/sqlquery 7.x 把 groupBy() 的元素类型收窄为 string，
            // 列名统一转成字符串后再交给 Aura
            $groupBy = [];
            foreach ($columns as $key => $column) {
                $groupBy[$key] = self::normalizeColumnName($column);
            }
            $query->groupBy($groupBy);
        }

        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function execute(): bool
    {
        return $this->doQuery();
    }

    /**
     * {@inheritdoc}
     */
    public function query(): static
    {
        $this->doQuery();

        return $this;
    }

    /**
     * @param array<mixed> $args
     *
     * @return static
     */
    public function __call(string $method, array $args)
    {
        $this->query->$method(...$args);

        return $this;
    }

    public function getStatement(): string
    {
        return (string) $this->query->getStatement();
    }

    /** @noinspection PhpUnused */
    public function getPdoStatement(): \PDOStatement
    {
        $this->checkPdoStatement();

        return $this->requirePdoStatement();
    }

    /**
     * @return array<mixed>
     */
    public function getBindValues(): array
    {
        return $this->query->getBindValues();
    }

    /**
     * {@inheritdoc}
     */
    public function rowCount(): int
    {
        $this->checkPdoStatement();

        return $this->requirePdoStatement()->rowCount();
    }

    public function fetch(?int $fetchStyle = null): mixed
    {
        $this->checkPdoStatement();

        if (isset($fetchStyle)) {
            return $this->requirePdoStatement()->fetch($fetchStyle);
        }

        return $this->requirePdoStatement()->fetch();
    }

    public function fetchColumn(int $columnNumber = 0): mixed
    {
        $this->checkPdoStatement();

        return $this->requirePdoStatement()->fetchColumn($columnNumber);
    }

    /**
     * @return array<mixed>
     */
    public function fetchAll(?int $fetchStyle = null): array
    {
        $this->checkPdoStatement();

        if (isset($fetchStyle)) {
            return $this->requirePdoStatement()->fetchAll($fetchStyle);
        }

        return $this->requirePdoStatement()->fetchAll();
    }

    protected function doQuery(): bool
    {
        // 重置为本次执行的起点：构造期的查询构建耗时不应计入执行时长，
        // 同一语句重复 execute 也不应累加
        $this->startTime = microtime(true);
        $conn = $this->pool->take();
        try {
            try {
                return $this->queryAndDispatch($conn);
            } catch (\PDOException|\ErrorException $e) {
                // 断连判定用 isDisconnectError（含 ErrorException）：mysqlnd
                // 网络层告警可能被应用全局 error handler 升级成 ErrorException，
                // 只认 PDOException 会漏掉「服务端已断连」需重建的现场
                if (!ErrorCode::isDisconnectError($e)) {
                    throw $e;
                }
            }
            // 连接丢失类错误：断开重连后重试一次
            $conn->disconnect();
            $conn->connectToDatabase();

            return $this->queryAndDispatch($conn);
        } catch (\PDOException $e) {
            $this->eventDispatcher->dispatch(new StatementQueriedEvent($this, $e));
            throw PdoExceptionTranslator::translate($e);
        } catch (\ErrorException $e) {
            $this->eventDispatcher->dispatch(new StatementQueriedEvent($this, $e));
            throw $e;
        } finally {
            $this->pool->release($conn);
        }
    }

    private function queryAndDispatch(ConnectionInterface $conn): bool
    {
        $result = $this->doQueryOnce($conn);
        $this->eventDispatcher->dispatch(new StatementQueriedEvent($this));

        return $result;
    }

    private function requirePdoStatement(): \PDOStatement
    {
        if (null === $this->pdoStatement) {
            throw new \RuntimeException('Statement has not been executed');
        }

        return $this->pdoStatement;
    }

    private function doQueryOnce(ConnectionInterface $conn): bool
    {
        [$statementString, $bindValues] = $this->buildExecutableQuery();
        $statement = $conn->prepare($statementString);
        if (false === $statement) {
            throw new \RuntimeException('Failed to prepare statement');
        }
        $this->pdoStatement = $statement;
        $pdoStatement = $this->requirePdoStatement();
        foreach ($bindValues as $key => $value) {
            if ($value instanceof \DateTimeInterface) {
                $value = $value->format('Y-m-d H:i:s');
            } elseif (is_bool($value)) {
                // PDO 以 PARAM_STR 绑定布尔值会把 false 写成空字符串，
                // 按 0/1 绑定才能保持布尔语义（null 由 PDO 绑定为 SQL NULL）
                $value = $value ? 1 : 0;
            }
            if (is_int($key)) {
                // "?" 占位符按位置绑定，PDO 位置参数从 1 开始
                if (is_int($value)) {
                    $pdoStatement->bindValue($key + 1, $value, \PDO::PARAM_INT);
                } else {
                    $pdoStatement->bindValue($key + 1, $value);
                }
            } elseif (is_int($value)) {
                $pdoStatement->bindValue(':'.$key, $value, \PDO::PARAM_INT);
            } else {
                $pdoStatement->bindValue(':'.$key, $value);
            }
        }
        // @ 只压制诊断输出，不影响断连自愈（理由与实测见 Connection::exec()）：
        // 守规矩的应用 error handler 在 @ 下不升级 mysqlnd 告警，但 PDO 随后
        // 抛 PDOException 2006/2013，仍进 doQuery() 的 catch
        $result = @$pdoStatement->execute();
        if (false === $result) {
            // 执行失败的信息必须带 SQL 上下文，否则无法定位是哪条语句出错
            $errorInfo = $pdoStatement->errorInfo();
            throw new ExecutionFailException(sprintf('Execution of statement failed: %s: %s%s', implode(',', $errorInfo), "\n", $this->getStatement()));
        }
        if ($this->query instanceof InsertInterface) {
            try {
                $lastInsertId = $conn->lastInsertId();
                if (false !== $lastInsertId) {
                    $this->lastInsertId = $lastInsertId;
                }
            } catch (\PDOException) {
                // pass
            }
        }

        return $result;
    }

    /**
     * 生成可执行的 SQL 与绑定值。
     *
     * 同一条语句混用 "?"（位置）与 ":name"（命名）占位符时，PDO 无法把两类
     * 参数正确绑到一起（SQLite 静默错绑，MySQL 报 SQLSTATE HY093），例如
     * UPDATE 的 SET 段来自 cols()/set() 的命名占位符，而 WHERE 段来自
     * where()/in() 的 "?"。此时把 SQL 中的 "?" 按出现顺序改写为生成的
     * 命名占位符，统一走命名绑定。
     *
     * @return array{0: string, 1: array<mixed>}
     */
    private function buildExecutableQuery(): array
    {
        $sql = $this->query->getStatement();
        $bindValues = $this->query->getBindValues();
        $positional = [];
        foreach ($bindValues as $key => $value) {
            if (is_int($key)) {
                $positional[$key] = $value;
            }
        }
        // 命名与位置占位符混用时才需要改写；纯位置语句直接按位置绑定
        if ([] !== $positional && count($positional) !== count($bindValues)) {
            ksort($positional);
            $sql = $this->replacePositionalPlaceholders($sql, count($positional));
            $named = [];
            foreach ($bindValues as $key => $value) {
                if (is_string($key)) {
                    $named[$key] = $value;
                }
            }
            $seq = 0;
            foreach ($positional as $value) {
                // ksort 后按序对应 SQL 中第 $seq 个 "?"
                $named[self::POSITIONAL_PLACEHOLDER_PREFIX.$seq++] = $value;
            }
            $bindValues = $named;
        }

        return [$sql, $bindValues];
    }

    /**
     * 把 SQL 中的 "?" 占位符按出现顺序改写为生成的命名占位符。
     */
    private function replacePositionalPlaceholders(string $sql, int $count): string
    {
        $result = '';
        $index = 0;
        $inLiteral = false;
        $length = strlen($sql);
        for ($i = 0; $i < $length; ++$i) {
            $char = $sql[$i];
            if ("'" === $char) {
                // 跳过 SQL 字符串字面量（含 '' 转义），字面量里的 "?" 不能改写
                $inLiteral = !$inLiteral;
                $result .= $char;
                continue;
            }
            if ('?' === $char && !$inLiteral) {
                if ($index >= $count) {
                    throw new \LogicException(sprintf('Cannot rewrite more than %d "?" placeholders for %d positional bind values in: %s', $count, $count, $sql));
                }
                $result .= ':'.self::POSITIONAL_PLACEHOLDER_PREFIX.($index++);
                continue;
            }
            $result .= $char;
        }
        if ($index !== $count) {
            throw new \LogicException(sprintf('Cannot rewrite %d "?" placeholders for %d positional bind values in: %s', $index, $count, $sql));
        }

        return $result;
    }

    /**
     * @param array<mixed> $condition
     */
    protected function addWhere(array $condition, string $op = self::OPERATOR_AND): void
    {
        foreach ($condition as $key => $value) {
            if (is_array($value)) {
                if (self::OPERATOR_OR === $op) {
                    throw new \InvalidArgumentException('orWhere does not support in operator yet');
                }
                $this->in($key, $value);
                unset($condition[$key]);
            }
        }
        if (!empty($condition)) {
            $cond = '('.implode(' AND ', array_map(static function ($field) {
                return $field.'=?';
            }, array_keys($condition))).')';
            [$cond, $args] = $this->expandPositionalBinds($cond, array_values($condition));

            /** @var WhereInterface $query */
            $query = $this->query; // @phpstan-ignore varTag.nativeType
            if (self::OPERATOR_AND === $op) {
                $query->where($cond, $args);
            } else {
                $query->orWhere($cond, $args);
            }
        }
    }

    /**
     * @param array<mixed> $values
     */
    protected function addInWhere(string $field, array $values, string $op = self::OPERATOR_AND, string $in = 'IN'): static
    {
        // 空值集生成 `field IN ()` 非法 SQL，统一在此显式拒绝
        if (empty($values)) {
            throw new \InvalidArgumentException('Cannot bind empty value for in statement');
        }
        $condition = sprintf('%s %s (%s)', $field, $in, implode(',', array_fill(0, count($values), '?')));
        [$condition, $bind] = $this->expandPositionalBinds($condition, array_values($values));
        /** @var WhereInterface $query */
        $query = $this->query; // @phpstan-ignore varTag.nativeType
        if (self::OPERATOR_AND === $op) {
            $query->where($condition, $bind);
        } else {
            $query->orWhere($condition, $bind);
        }

        return $this;
    }

    protected function checkPdoStatement(): void
    {
        if (null === $this->pdoStatement) {
            throw new \BadMethodCallException('statement is not available');
        }
    }
}
