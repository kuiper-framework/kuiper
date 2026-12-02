# 分片

## 概述

kuiper/db 支持按分片键把一张逻辑表路由到多个物理库 / 表：实体属性标 `#[ShardKey]`，仓储继承 `AbstractShardingCrudRepository`，路由策略（`Strategy`）按分片键值计算库号与表名。查询必须携带**全部**分片键，单分区路由；写操作按分片键分组后跨分片 fan-out。

## 快速开始

### 1. 实体标注分片键

```php
<?php

declare(strict_types=1);

namespace App\Entity;

use kuiper\db\attribute\Entity;
use kuiper\db\attribute\GeneratedValue;
use kuiper\db\attribute\Id;
use kuiper\db\attribute\ShardKey;
use kuiper\db\attribute\Table;

#[Entity]
#[Table('orders')]
class Order
{
    #[Id]
    #[GeneratedValue]
    private ?int $id = null;

    #[ShardKey]              // 分片键：订单属于哪个用户
    private int $userId;

    private string $status;

    // ...
}
```

没有 `#[ShardKey]` 属性的实体在仓储构造时抛 `MetaModelException`。

### 2. 组装 Cluster 与策略

分片环境下业务自己组装 `Cluster`（不使用 `DbConfiguration` 的单库连接池）：

```php
<?php

declare(strict_types=1);

use kuiper\db\ConnectionPoolInterface;
use kuiper\db\sharding\Cluster;
use kuiper\db\sharding\Strategy;
use kuiper\db\sharding\rule\HashRule;

$strategy = new Strategy();
$strategy->setDbRule(new HashRule('user_id', 4));        // 按 user_id 绝对值取模分 4 个库
$strategy->setTableRule(new HashRule('user_id', 32));    // 每库 32 张表（orders_00 ~ orders_31）

/** @var array<int, ConnectionPoolInterface> $pools 每个分片库一个连接池，键为连接编号 */
$cluster = new Cluster($pools, $queryFactory, $eventDispatcher);
$cluster->setTableStrategy('orders', $strategy);
```

`Strategy` 的表名格式默认 `%s_%02d`（`orders_00`）。**库与表是两个独立维度**：`setDbRule()` 决定连接编号，`setTableRule()` 决定物理表名。

`Cluster` 构造接收三个参数：`array&lt;int, ConnectionPoolInterface&gt;`（分片库连接池列表，键为连接编号）、`QueryFactory`（SQL 方言工厂）、`EventDispatcherInterface`（事件分发器，`ShardTableNotExistEvent` 经它分发）。

### 3. 定义分片仓储

```php
<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Order;
use kuiper\db\sharding\AbstractShardingCrudRepository;
use kuiper\db\attribute\Repository;

#[Repository(Order::class)]
class OrderRepository extends AbstractShardingCrudRepository
{
    public function findByUserAndStatus(int $userId, string $status): array
    {
        // 条件必须含全部分片键（user_id）
        return $this->findAllBy(
            \kuiper\db\Criteria::create()
                ->where('user_id', $userId)
                ->where('status', $status)
        );
    }
}
```

分片仓储的构造需要 `ClusterInterface`（业务组装后注入），其余参数与普通仓储一致。

## 路由规则

`kuiper\db\sharding\rule` 下的规则类（`RuleInterface`，`getPartition(array $fields)` 返回分区号）：

| 规则 | 构造参数 | 路由逻辑 |
|------|----------|----------|
| `HashRule` | `($field, $bucket)` | 字段值必须是整数（否则抛异常），取 `abs(intval($value)) % $bucket`；`bucket < 1` 构造期抛异常 |
| `StringHashRule` | `($field, $bucket, $hashFunction = 'crc32')` | 字符串字段经哈希函数（默认 `crc32`，可为 callable）后再取模 |
| `MonthlyRule` | `($field, $timezone = UTC)` | 字段值必须是日期字符串，按注入时区解析后路由到 `ym` 格式月份分区（如 `2612`）；无时区字符串按注入时区解释，带时区的统一换算——同一输入在任何节点、任何 date_default_timezone 下都落同一分片 |
| `EqualToRule` | `($field)` | 字段值（int/string）直接作为分区号 |
| `IdentityRule` | `($id)` | 固定分区号，全部数据路由到同一分区 |

规则按 `getField()` 声明它消费哪个分片键字段；`Strategy::getFields()` 汇总全部规则需要的字段。`getPartition(array $fields)` 从字段集合里取自己字段的值计算，字段缺失时报错。

## API 语义与限制

`AbstractShardingCrudRepository` 覆写的公有仓储方法只有四个，按语义分两类：

**跨分片（按分片键分组 fan-out 后聚合）**：

- `batchInsert()` —— 按分片键分组，每组各自插入后展平结果
- `batchUpdate()` —— 同上，逐组更新后展平结果
- `findAllByNaturalId()` —— 按分片键分组查询后展平结果

**仅作用单分区（路由到当前连接/分区，不跨分片）**：

- `findAllBy()` / `findFirstBy()` / `count()` / `query()` / `deleteAllBy()` / `updateBy()` 等（继承父类实现）
- `findByNaturalId()` —— 覆写为按示例对象的分片键字段路由到**单个**分区（`LIMIT 1`），不跨分片
- `save()` —— **未覆写**，继承父类实现，按实体自身的分片键值路由到单个分区
- `batchSave()` —— **未覆写**，继承父类实现，但父类内部调用的是被覆写后的 `batchInsert()` / `batchUpdate()`，因此间接具备 fan-out 语义（注意父类先按「新增 / 更新」拆成两批，fan-out 分组在两批内各自进行）

::: warning 源码类注释与实现有出入
`AbstractShardingCrudRepository` 的类注释把 `findByNaturalId()` / `saveAll()` 列进跨分片清单，但 `saveAll()` 在代码中并不存在（真实方法名是 `batchSave()`），`findByNaturalId()` 的实现也只路由单个分区。以上表格以实际覆写的方法为准。
:::

⚠️ **重要**：单分区方法返回的是**被路由分区的数据**——例如 `count()` 返回的是路由到的分区的行数，不是全表行数。需要跨分区统计时按分区逐个查询自行聚合。

### 查询必须携带全部分片键

查询在路由阶段就要拿到全部分片键，缺键与多值的报错形态如下：

- **缺分片键**：路由先于 `checkShardFields()` 兜底校验触发，规则层先抛 `InvalidArgumentException("Sharding field \"user_id\" is missing")`；`Shard fields [...] are required for table ...` 是语句执行期的兜底消息，正常路径看不到它
- **分片键多值显式抛异常**：分片键上出现数组条件时抛 `InvalidArgumentException("Sharding field \"user_id\" has multiple values, query must be fanned out per partition")`——单分区路由无法表达跨分片 fan-out，静默取首元素会让其它分片的行被漏查。注意该报错只在**数组条件形态**成立（如 `findAllBy(['user_id' => [1, 2]])`）；`Criteria::in()` 形态的 IN 值不进绑定值（`getBindValues()` 只收等值条件），路由拿不到分片键，实际抛出的是 `Sharding fields are empty`
- 分片键值为 null：抛 `InvalidArgumentException`
- 非分片键的数组条件不受影响

### 写入一致性

跨分区语句不允许在一条连接上混用：`Statement::setTable()` 检测到本次路由的连接编号与语句此前路由的不一致时抛 `InvalidArgumentException`——一条 SQL 只能落在一个分区。

## 表不存在事件

分片表（尤其是月表）首次写入时物理表可能尚未创建。`kuiper\db\sharding\Statement` 执行失败且 SQLSTATE 为 `42S02`（表不存在，`SqlState::BAD_TABLE`）时分发 `ShardTableNotExistEvent`（实现了 `StoppableEventInterface`）：

- 监听器可以建表后调用事件的 `markTableCreated()`（`tableCreated` 置 true，只能置 true）并 `stopPropagation()`
- Statement 检测到 `isTableCreated()` 为 true 时**重试原语句**

::: warning `setTableCreated()` 已废弃
`ShardTableNotExistEvent::setTableCreated(bool)` 带 `@deprecated` 注解——允许置回 `false` 会破坏「建表后重试」的握手协议，下个大版本移除。请改用 `markTableCreated()`。
:::

框架提供现成的监听器 `AutoCreateShardTable`（`kuiper\db\event\listener`），按分片表结构自动建表；需要自定义建表逻辑（如预建未来几个月的表）时监听同一事件即可。

```php
<?php

declare(strict_types=1);

use kuiper\event\attribute\EventListener;
use kuiper\event\EventListenerInterface;
use kuiper\db\event\ShardTableNotExistEvent;

#[EventListener(ShardTableNotExistEvent::class)]
class PreCreateShardTables implements EventListenerInterface
{
    public function __invoke(object $event): void
    {
        // ...建表逻辑
        $event->markTableCreated();
        $event->stopPropagation();
    }

    public function getSubscribedEvent(): string
    {
        return ShardTableNotExistEvent::class;
    }
}
```

## 限制汇总

1. 查询条件必须包含实体全部 `#[ShardKey]` 字段，否则抛异常
2. 分片键上的 `IN` / 多值条件抛异常（fan-out 需自行按分区逐个查询）
3. `findAllBy()` / `count()` 等只路由单分区，结果不含其他分区
4. 一条语句只能路由到一个分区（跨分区写入须分组 fan-out）
5. 分片键值不可为 null

## 相关页面

- [CRUD 仓储](crud-repository) - 实体属性全集（含 `#[ShardKey]`）
- [查询构建](query-builder) - Criteria 条件写法
- [事件与可观测](events-and-observability) - 分片相关事件
