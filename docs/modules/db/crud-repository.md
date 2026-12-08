# CRUD 仓储

## 概述

实体是一个普通 PHP 类，用属性注解声明表与列的映射；仓储继承 `AbstractCrudRepository` 获得全套 CRUD 方法。元数据由 `MetaModelFactory` 从仓储类声明的实体解析并缓存。

## 属性注解全集

`kuiper\db\attribute` 下的全部注解（逐一核对源码）：

| 注解 | 目标 | 参数 | 说明 |
|------|------|------|------|
| `#[Entity]` | 类 | — | 声明实体类（无参数） |
| `#[Table('users')]` | 类 | 表名 | 显式表名；缺省用类短名蛇形化 + 全局前缀 |
| `#[Column('user_name')]` | 属性 | 列名 | 显式列名；缺省用属性名蛇形化 |
| `#[Id]` | 属性 | — | 主键标记 |
| `#[GeneratedValue]` | 属性 | 策略（默认 `AUTO`） | 数据库自增生成；**只支持 `AUTO`**，其他取值构造期抛 `InvalidArgumentException` |
| `#[NaturalId]` | 属性 | 可选名字 | 自然键标记；`findByNaturalId()` 按全部自然键查询 |
| `#[Transient]` | 属性 | — | 排除该属性，不映射为列 |
| `#[Convert(FooConverter::class)]` | 属性 | 转换器名 | 指定该列的类型转换器（见[类型转换](converters)） |
| `#[Enumerated]` | 属性 | — | **已废弃**：v0.9 起枚举转换由 `PhpEnumConverter` 依据 `\UnitEnum` 自动识别，加了也不生效 |
| `#[CreationTimestamp]` | 属性 | — | insert 时自动填充创建时间 |
| `#[UpdateTimestamp]` | 属性 | — | insert 与 update 时自动填充更新时间 |
| `#[Embeddable]` | 类 | — | 可嵌入对象：实体属性类型标 `#[Embeddable]` 的类，其属性展开为宿主表的列 |
| `#[ShardKey]` | 属性 | — | 分片键标记（见[分片](sharding)） |
| `#[Repository(Entity::class)]` | 仓储类 | 实体类名 | 继承自 `#[Service]`，仓储类即 DI 组件；`MetaModelFactory` 据此解析实体 |

## 实体定义示例

```php
<?php

declare(strict_types=1);

namespace App\Entity;

use kuiper\db\attribute\Column;
use kuiper\db\attribute\CreationTimestamp;
use kuiper\db\attribute\Entity;
use kuiper\db\attribute\GeneratedValue;
use kuiper\db\attribute\Id;
use kuiper\db\attribute\UpdateTimestamp;

#[Entity]
#[Table('users')]
class User
{
    #[Id]
    #[GeneratedValue]           // 数据库自增；插入后自动回填 lastInsertId
    private ?int $id = null;

    #[Column('user_name')]      // 显式列名
    private string $userName;

    private string $email;      // 无注解：列名 email（蛇形化结果不变）

    #[CreationTimestamp]
    private ?\DateTimeInterface $createdAt = null;

    #[UpdateTimestamp]
    private ?\DateTimeInterface $updatedAt = null;

    #[Transient]
    private ?string $cacheKey = null;   // 不映射为列
}
```

命名规则：`#[Column]` / `#[Table]` 注解值优先；否则属性名 / 类短名经 `Text::snakeCase()` 蛇形化（`userName` → `user_name`、`UserOrder` → `user_order`），表名再拼全局前缀（`application.database.table_prefix`）。

### 主键生成

`#[Id] #[GeneratedValue]`（AUTO 策略，数据库自增）：

- **insert**: 自增列值为 null（未赋值，含声明默认值 0）时整列从 INSERT 中剔除，交给数据库生成——不写显式 NULL，避免 pgsql 的 IDENTITY 列拒绝；插入后用 `lastInsertId()` 回填实体
- **update**: 主键值就是声明默认值（如 `public int $id = 0`）时抛 `InvalidArgumentException`——不能生成 `WHERE id = 0` 的更新
- **save**: 主键未赋值 → `insert()`；已赋值 → `update()`

### 按唯一键更新

`update()` 优先按主键定位，主键未赋值时直接抛异常。只有唯一键、没有主键值的更新场景
（如事件处理器按业务标识回写）用显式入口 `updateByNaturalId()`：

```php
$update = new User();
$update->userName = 'foo';   // #[NaturalId]，定位键
$update->email = 'new@example.com';
$affected = $repository->updateByNaturalId($update);   // WHERE user_name = 'foo'
```

- 定位键**始终是全部 `#[NaturalId]` 属性**（复合唯一键按 AND 组合），不做主键卫语句检查
- 主键列不进 `SET` 段：实体上的主键值（含已赋值的情况）不影响落库内容
- 返回受影响行数：`0` 表示唯一键没有命中任何行——`update()` 不返回行数，
  需要观测「静默 0 行更新」时用本方法
- 缺少 `#[NaturalId]` 注解或唯一键值含 null 时抛 `InvalidArgumentException`；
  `update()` 的默认行为（主键定位/主键未赋值抛异常）保持不变
- 需要把唯一键的值本身从 A 改成 B 时用 `updateBy()`：以旧值作定位条件、新值进更新列

### 时间戳填充

`#[CreationTimestamp]` / `#[UpdateTimestamp]` 由仓储在构建 INSERT / UPDATE 语句时自动填充，填充值是 `DateTimeFactoryInterface::currentTimeString()` 产出的字符串（`Y-m-d H:i:s`）；写回实体属性时经该列的转换器（`DateTimeConverter`）解析成日期时间对象——装了 Carbon 得到 `\Carbon\CarbonImmutable`，否则得到原生 `\DateTimeImmutable`。

### 嵌入对象

属性类型是标了 `#[Embeddable]` 的类时，该属性展开为嵌入类属性对应的列（列名不加外层前缀）：嵌入类**内部**属性上的 `#[Column]` 生效（显式列名优先于蛇形化结果），而实体上那个「嵌入类型属性」自身的 `#[Column]` 不生效——它只负责声明这是一个嵌入对象。嵌入属性类型未注册转换器且不是枚举时按嵌入对象展开，否则仍按单列转换：

```php
<?php

declare(strict_types=1);

use kuiper\db\attribute\Embeddable;

#[Embeddable]
class Address
{
    private string $city;
    private string $street;
}

#[Entity]
class Customer
{
    #[Id]
    #[GeneratedValue]
    private ?int $id = null;

    private Address $address;   // 展开为 city / street 两列
}
```

嵌入类缺 `#[Embeddable]` 注解、类型不是类或类不存在时，元数据解析抛 `MetaModelException`。

## 仓储方法

`AbstractCrudRepository` / `CrudRepositoryInterface` 的方法全集：

| 方法 | 说明 |
|------|------|
| `insert(object $entity): object` | 插入实体，回填自增主键 |
| `batchInsert(array $entities): array` | 批量插入（`addRow()` 多行一条语句） |
| `update(object $entity): object` | 按主键更新；**null 属性列保持数据库原值**（需要写 NULL 用 `updateBy()`）；主键未赋值抛异常 |
| `batchUpdate(array $entities): array` | 逐个 update |
| `save(object $entity): object` | 主键未赋值 insert，否则 update |
| `batchSave(array $entities): array` | 逐个 save |
| `updateBy(mixed $criteria, array\|callable $update): void` | 按条件更新（`$update` 为列值数组或接收 Statement 的 callable） |
| `updateByNaturalId(object $entity): int` | 按全部 `#[NaturalId]` 唯一键定位更新实体（跳过主键卫语句）；返回受影响行数，0 表示唯一键未命中 |
| `findById(mixed $id): ?object` | 按主键查，找不到返回 null |
| `existsById(mixed $id): bool` | 主键存在性 |
| `findFirstBy(mixed $criteria): ?object` | 条件查询，`LIMIT 1` |
| `findByNaturalId(object $example): ?object` | 按实体示例的全部 `#[NaturalId]` 属性值查询 |
| `findAllByNaturalId(array $examples): array` | 多个自然键批量查询 |
| `findAllById(array $ids): array` | 主键 `IN` 查询（**空列表直接返回 `[]`**，不抛异常——调用方无需自己判空） |
| `findAllBy(mixed $criteria): array` | 条件查询全部 |
| `query(mixed $criteria): array` | 同 `findAllBy` |
| `count(mixed $criteria): int` | 条件计数 |
| `deleteById(mixed $id): void` | 按主键删除 |
| `delete(object $entity): void` | 按实体主键删除 |
| `deleteFirstBy(mixed $criteria): void` | 删除条件命中的第一条 |
| `deleteAllById(array $ids): void` | 主键 IN 删除 |
| `deleteAll(array $entities): void` | 按实体主键批量删除 |
| `deleteAllBy(mixed $criteria): void` | 条件删除 |
| `getQueryBuilder(): QueryBuilderInterface` | 拿底层查询构建器（构建器本身**不绑定表**，调用 `from()` / `insert()` / `update()` / `delete()` 时才指定表名） |
| `getMetaModel(): MetaModelInterface` | 拿实体元数据 |

### criteria 参数形态

所有 `*By($criteria)` 方法的条件参数接受三种形态（`buildStatement()` 判定顺序）：

1. **`Criteria` 对象**: 面向对象条件，经 `MetaModel::filterCriteria()` 把列名解析为实际列（含别名），见[查询构建](query-builder)
2. **非空数组**: 列名 => 值 的等值条件（空数组抛 `InvalidArgumentException`）
3. **callable**: 接收 `StatementInterface` 返回它的闭包，自由定制 SQL

### 批量插入

`batchInsert()` 把多行合并为一条多值 INSERT（`addRow()`），全部行共用同一语句执行；自增主键回填取 `lastInsertId()`。

## 定义仓储

```php
<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\User;
use kuiper\db\AbstractCrudRepository;
use kuiper\db\attribute\Repository;

#[Repository(User::class)]
class UserRepository extends AbstractCrudRepository
{
    // 通用方法之外，按业务补充领域查询方法
}
```

- `#[Repository]` 让仓储类进入组件扫描，业务直接注入仓储类
- `MetaModelFactory` 从 `#[Repository]` 的实体类名解析元数据；仓储构造函数（`QueryBuilderInterface` / `MetaModelFactoryInterface` / `DateTimeFactoryInterface`）由容器自动注入
- 元数据解析结果由 `MetaModelFactory` **按实体类名缓存**（`MetaModelFactory::$cache` 的键是实体类名）：同一个实体类的多个仓储共用同一份元数据，不重复解析；不同实体类各自解析

## 相关页面

- [查询构建](query-builder) - Criteria 与 QueryBuilder
- [类型转换](converters) - 属性值与列值的转换
- [配置指南](configuration) - 连接与命名策略配置
