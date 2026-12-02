# 查询构建

## 概述

kuiper/db 提供两层查询 API：

- **`Criteria`**: 面向条件的构建器，与仓储方法（`findAllBy()` 等）配合使用，条件经 `MetaModel::filterCriteria()` 解析为实际列名
- **`QueryBuilder`**: 底层 SQL 构建器，包装 aura/sqlquery 的 `QueryFactory`，从 `getQueryBuilder()` 获取，适合仓储通用方法覆盖不到的复杂查询

SQL 的最终执行都落到 `Statement`（带参数绑定、执行计时与事件分发）。

## Criteria

`Criteria::create()` 起手，链式组合条件：

```php
<?php

declare(strict_types=1);

use kuiper\db\Criteria;
use kuiper\db\criteria\Sort;

$criteria = Criteria::create()
    ->select('id', 'user_name', 'email')      // 投影列（缺省取实体全部列）
    ->where('status', 'ACTIVE')               // 等值
    ->like('user_name', '%alice%')            // LIKE
    ->in('dept_id', [1, 2, 3])                // IN
    ->orderBy(['id' => Sort::DESC])           // 排序（键值对形态，也可写 [Sort::descend('id')]）
    ->limit(20)
    ->offset(40);                             // 第 3 页，每页 20 条

$users = $repository->findAllBy($criteria);
```

### 条件方法

| 方法 | 签名 | 生成的条件 |
|------|------|-----------|
| `where()` | `where(string $column, mixed $value, string $op = '=')` | 等值或指定运算符（`OPERATOR_EQUAL` / `OPERATOR_IN` / `OPERATOR_NOT_IN` / `OPERATOR_LIKE` / `OPERATOR_NOT_LIKE` 常量） |
| `orWhere()` | 同上 | 与前面的条件 OR 连接 |
| `like()` / `notLike()` | `like(string $column, mixed $value)` | LIKE / NOT LIKE |
| `in()` / `notIn()` | `in(string $column, array $value)` | IN / NOT IN |
| `expression()` | `expression(string $expression, ...$bindValues)` | 原生表达式 + 绑定值 |
| `and()` / `or()` / `not()` | `and(Criteria $criteria)` | 把嵌套 Criteria 的条件合并进来（AND / OR 连接 / 取反） |

多个 `where()` 调用之间是 AND 连接；`orWhere()` 把下一个条件 OR 进来。嵌套用对象组合表达：`and()` / `or()` 接收**单个** Criteria（其内部条件先各自组合好），`not()` 把嵌套条件包一层 NOT：

> ⚠️ **方言限制**：`not()` 生成的片段是 `!(...)`（逻辑非 `!`）。MySQL 接受这种写法，SQLite / PostgreSQL 不支持（SQLite 执行时报 `unrecognized token: "!"`）。跨方言查询改用取反条件方法表达（`notIn()` / `notLike()`，或 `where()` 搭配 `!=` 运算符）。

```php
<?php

declare(strict_types=1);

use kuiper\db\Criteria;

// status = 'ACTIVE' AND (dept_id = 1 OR dept_id = 2)
$criteria = Criteria::create()
    ->where('status', 'ACTIVE')
    ->and(
        // 嵌套 Criteria 内部先组合好 OR，再以 AND 并入外层
        Criteria::create()->where('dept_id', 1)->orWhere('dept_id', 2)
    );
```

### 排序、分页与分组

- `orderBy(array $columns)`: 排序，两种形态可混用
  - **键值对形态**：`['id' => Sort::DESC]`——键为列名，值为方向（`'ASC'` / `'DESC'` 字符串或 `Sort` 实例，小写 `'desc'` 会归一化为大写）；方向非法（如 `'sideways'`）在调用时立即抛 `InvalidArgumentException`
  - **列表形态**：`[Sort::descend('id')]`——元素为 `kuiper\db\criteria\Sort` 实例；混入非 `Sort` 元素在 `buildStatement()` 时抛 `InvalidArgumentException`
- `limit(int $limit, ?int $offset = null)` 与 `offset(int $offset)`: 分页（`LIMIT ... OFFSET ...`）
- `groupBy(array $columns)`: 分组列

### 别名与过滤

- `alias(array $columnAlias)`: 列别名映射，`filterCriteria()` 解析条件里的列名时同时认识别名
- `filter(CriteriaFilterInterface|callable $filter)`: 自定义条件过滤钩子（如自动附加软删除条件）

### 绑定值

- `getBindValues()`: 只收录 `where()` 的**等值条件**（运算符为 `'='`，含显式传 `'='` 的写法），键为列名——分片路由用它提取分片键。`orWhere()` 不进这里（实现只在 `where()` 里记录），需要被路由提取的分片键请用 `where()` 而不是 `orWhere()`
- `getNamedBindValues()`: 按列名 / 参数名键控的**全部具名条件**绑定值——`where()` / `orWhere()` / `like()` / `in()` / `not()` 的值都收录，`in()` 的值以数组整体作为该键的值；同一列名出现多次时保留首次；`expression()` 的原生表达式按位置占位符绑定，没有列名，不收录

测试里要按列名检查绑定值时用 `getNamedBindValues()`（见[数据库测试](testing)）。

### 排序键值对形态示例

`orderBy()` 的键值对形态（键=列名，值=方向）在调用时归一化为 `Sort` 实例，可与列表形态混用。下面的例子同时演示它与 `getNamedBindValues()` 的配合：

```php
<?php

declare(strict_types=1);

use kuiper\db\Criteria;
use kuiper\db\criteria\Sort;

$criteria = Criteria::create()
    ->where('status', 'ACTIVE')
    ->like('user_name', '%alice%')
    ->in('dept_id', [1, 2, 3])
    ->orderBy(['id' => Sort::DESC, 'created_at' => 'asc'])
    ->limit(20);

// 键值对形态归一化为 Sort 实例，字符串方向会转成大写
foreach ($criteria->getOrderBy() as $sort) {
    echo $sort, PHP_EOL;
}
// id DESC
// created_at ASC

// getBindValues()：只有等值条件
var_export($criteria->getBindValues());
// ['status' => 'ACTIVE']

// getNamedBindValues()：全部具名条件，IN 的值是数组整体
var_export($criteria->getNamedBindValues());
// ['status' => 'ACTIVE', 'user_name' => '%alice%', 'dept_id' => [1, 2, 3]]
```

::: tip 两者的选择
分片路由依赖 `getBindValues()` 的「只收 `where()` 等值条件」语义，不要改用 `getNamedBindValues()` 提取分片键；按列名断言 / 取值（如写测试、构造审计日志）用 `getNamedBindValues()`。
:::

### matches（自然键批量查询）

`matches(array $naturalIds, array $columns)` 构造「多组自然键取 OR」的条件，是 `findAllByNaturalId()` 的底层实现——每组键值 AND、组间 OR。

## QueryBuilder 与 Statement

仓储的 `getQueryBuilder()` 返回底层构建器本身（表名在调用 `from()` / `insert()` / `update()` / `delete()` 时才指定，仓储内部用的是实体表名）；也可以直接注入 `QueryBuilderInterface` 指定任意表：

```php
<?php

declare(strict_types=1);

use kuiper\db\QueryBuilderInterface;

class ReportRepository
{
    public function __construct(
        private readonly QueryBuilderInterface $queryBuilder
    ) {
    }

    /** @return array<array<mixed>> */
    public function countByDept(): array
    {
        $stmt = $this->queryBuilder->from('users')
            ->select('dept_id', 'COUNT(*) AS cnt')
            ->where('status = :status', ['status' => 'ACTIVE'])
            ->groupBy(['dept_id']);

        return $stmt->query()->fetchAll(\PDO::FETCH_ASSOC);
    }
}
```

`QueryBuilderInterface` 的四个入口分别返回对应类型的 Statement：

| 方法 | 生成 | 常用链式方法 |
|------|------|--------------|
| `from(string $table)` | SELECT | `select()` / `where()` / `in()` / `orderBy()` / `limit()` / `offset()` / `groupBy()` / `tableAlias()` |
| `insert(string $table)` | INSERT | `cols(array $values)` / `addRow(array $values)`（多行批量） |
| `update(string $table)` | UPDATE | `cols()` / `where()` |
| `delete(string $table)` | DELETE | `where()` / `limit()` |

条件方法既接受字符串条件（`'status = :status'`）+ 绑定值，也接受数组等值条件。`in()` / `notIn()` / `orWhere()` 等与 Criteria 同名方法语义一致。

### Statement 的执行与取数

| 方法 | 说明 |
|------|------|
| `execute(): bool` | 执行 INSERT / UPDATE / DELETE |
| `query()` | 执行 SELECT 并返回自身（链式取数） |
| `rowCount(): int` | 受影响行数 |
| `getLastInsertId(): ?string` | 自增主键（仅 insert 后有效） |
| `fetch(?int $fetchStyle)` / `fetchAll(?int $fetchStyle)` / `fetchColumn(int $n)` | 单行 / 全部行 / 单列 |
| `bindValue(string $name, mixed $value)` | 补充命名绑定 |
| `close(): void` | 释放 PDOStatement |

绑定值类型自动处理：`\DateTimeInterface` 格式化为 `Y-m-d H:i:s`；`bool` 按整数 `1/0` 绑定（PDO 按 `PARAM_STR` 绑定会把 `false` 写成空字符串）；整数按 `PARAM_INT` 绑定。

### 直接执行原生 SQL

`Connection`（PDO 子类）也可直接执行：

```php
<?php

declare(strict_types=1);

use kuiper\db\ConnectionInterface;

class MaintenanceService
{
    public function __construct(
        private readonly ConnectionInterface $connection
    ) {
    }

    public function archiveOldLogs(): void
    {
        // Connection::query() / exec()：带事件分发与异常翻译，但不做参数绑定
        // 需要绑定值时用 prepare() + execute()（prepare 成功后分发 SqlPreparedEvent）
        $stmt = $this->connection->prepare(
            'DELETE FROM logs WHERE created_at < ?'
        );
        if (false === $stmt) {
            throw new \RuntimeException('Failed to prepare statement');
        }

        // 时间格式与 DateTimeFactory::TIME_FORMAT 一致（Y-m-d H:i:s）
        $stmt->execute([date('Y-m-d H:i:s', strtotime('-90 days'))]);
    }
}
```

::: warning 参数绑定不要用 `query()`
`Connection::query()` 的签名是 `query($statement, $mode = null, ...$fetch_mode_args)`——第二个参数是 **PDO 的 fetch mode**（`int|null`），不是绑定值。传日期字符串会抛 `TypeError`（`PDO::query(): Argument #2 ($fetchMode) must be of type ?int, string given`）；而且 `PDO::query()` 根本不做参数绑定，SQL 里的 `?` 不会被替换。需要绑定值时用 `prepare()` + `execute()`。
:::

原生 `PDOStatement` 不经 kuiper 的 `Statement`：`StatementQueriedEvent`、异常翻译（`PdoExceptionTranslator`）与断线重连重试都不生效。要这些能力请走 `QueryBuilder` / `Statement`（见上文）。

连接池环境下应通过 `TransactionManager` 或仓储借连接（见[事务](transactions)），避免绕过池。

## 分页完整示例

```php
<?php

declare(strict_types=1);

use kuiper\db\Criteria;
use kuiper\db\criteria\Sort;

$page = 3;
$size = 20;

$criteria = Criteria::create()
    ->where('status', 'ACTIVE')
    ->orderBy(['id' => Sort::DESC])
    ->limit($size)
    ->offset(($page - 1) * $size);

$users = $repository->findAllBy($criteria);
$total = $repository->count(Criteria::create()->where('status', 'ACTIVE'));
```

分页查询与计数条件保持独立——count 不带 `limit` / `orderBy`。

## 相关页面

- [CRUD 仓储](crud-repository) - criteria 参数在仓储方法中的形态
- [类型转换](converters) - 条件值与列值的转换
- [事件与可观测](events-and-observability) - Statement 执行事件
