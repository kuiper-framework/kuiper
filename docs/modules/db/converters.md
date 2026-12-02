# 类型转换

## 概述

实体属性值与数据库列值之间的转换由 `AttributeConverterInterface` 体系完成。`AttributeConverterRegistry` 是转换器注册表（`DbConfiguration` 用 `createDefault()` 构建内置全集），元数据解析时按属性类型（或 `#[Convert]` 注解）查找转换器。

```php
<?php

declare(strict_types=1);

namespace kuiper\db\converter;

use kuiper\db\metadata\ColumnInterface;

interface AttributeConverterInterface
{
    /** 实体属性值 → 列值（写入方向） */
    public function convertToDatabaseColumn(mixed $attribute, ColumnInterface $column): mixed;

    /** 列值 → 实体属性值（读取方向） */
    public function convertToEntityAttribute(mixed $dbData, ColumnInterface $column): mixed;
}
```

## 转换器查找规则

`MetaModelFactory` 解析属性时的查找顺序（源码 `getAttributeConverter()`）：

1. **`#[Convert(转换器名)]`** 显式指定：按名字查注册表；未注册直接抛 `MetaModelException`（避免落到「类型不支持」分支掩盖真正原因）
2. **枚举类型**（属性类型是 `\UnitEnum` 子类）：按 `\UnitEnum::class` 键查注册表（默认 `PhpEnumConverter`，允许覆盖）
3. **按属性类型名**查注册表：`int` / `string` / `float` / `\DateTimeInterface` 等

都没有命中时按嵌入对象展开（见[CRUD 仓储](crud-repository)的嵌入对象一节）。

## 内置转换器

`AttributeConverterRegistry::createDefault()` 注册的转换器（多数同时注册「类型名」键与「类名」键）：

| 转换器 | 注册键 | 行为 |
|--------|--------|------|
| `PrimitiveConverter` | `int` / `string` / `float`（类型名键）+ 类名键 | 标量类型转换（含严格类型校验） |
| `BoolConverter` | `bool` / `BoolConverter::class` | 布尔 ↔ 整数 0/1 |
| `JsonConverter` | `JsonConverter::class` | 数组 ↔ JSON 字符串 |
| `JoinerConverter` | `JoinerConverter::class` | 字符串数组 ↔ 分隔符拼接（默认分隔符为竖线 &#124;；构造可指定分隔符，首尾包裹参数已废弃） |
| `PhpEnumConverter` | `\UnitEnum::class` | 枚举 ↔ backing value / case 名，见下文 |
| `DateTimeConverter` | `\DateTimeInterface::class` / 类名键 | 日期时间 ↔ 字符串（格式由 `DateTimeFactory` 决定） |
| `DateConverter` | `DateConverter::class` | 日期 ↔ 字符串（仅日期部分） |

::: warning 日期时间转换器是条件注册的
`DateTimeConverter` / `DateConverter` **只有在 `createDefault()` 传入 `DateTimeFactoryInterface` 时才注册**——`createDefault()`（无参）拿到的注册表里没有它们，日期时间属性会被当成嵌入对象解析并抛 `MetaModelException`。`DbConfiguration` 的 `attributeConverterRegistry` bean 传入了 `DateTimeFactoryInterface`，框架默认装配下这两个转换器是齐的；自己手工 `createDefault()` 时记得传参。
:::

另有一个可用的 `JsonObjectConverter`（对象 ↔ JSON 字符串），**不在默认全集里**——需要时自行注册到注册表。

⚠️ **按属性类型名精确查找**：注册表以属性类型的字面类名为键（`AttributeConverterRegistry::get($type->getName())`），不做类型层级匹配。日期时间属性必须声明为 `\DateTimeInterface`（含可空 `?\DateTimeInterface`）——写成 `?\DateTimeImmutable` 等具体子类会命中不到转换器，属性被当成嵌入对象解析，最终抛 `MetaModelException`。枚举同理：属性类型本身就是枚举类时走 `\UnitEnum::class` 键（见下文枚举转换），不受此约束影响。

`DateTimeConverter` / `DateConverter` 由 `DateTimeFactoryInterface` 构造——装了 Carbon 时由 `CarbonDateTimeFactory` 产出 `\Carbon\CarbonImmutable`，否则由 `DateTimeFactory` 产出原生 `\DateTimeImmutable`（见[配置指南](configuration)的条件装配）。

非嵌入对象的**对象类型属性**默认没有转换器（按嵌入对象展开）；需要单列存储对象时自定义转换器并 `#[Convert]` 指定。

## 枚举转换（PhpEnumConverter）

PHP 枚举自动识别，无需任何注解（`#[Enumerated]` 已废弃，加了也不生效，还会触发 `E_USER_DEPRECATED` 提示）：

```php
<?php

declare(strict_types=1);

enum OrderStatus: string      // Backed 枚举：列值 = backing value
{
    case Pending = 'pending';
    case Paid = 'paid';
}

enum Priority: int            // int backing：列值 = 整数
{
    case Low = 1;
    case High = 2;
}
```

**读写对称语义**：

- **写入**：`BackedEnum` 存 backing value（`'pending'` / `1`）；纯 `\UnitEnum`（非 backed）存 case 名（`'Pending'`）
- **读取**：`BackedEnum` 按 backing value 解析；PDO 在 MySQL emulated prepares 下会把 int 列读成字符串 `'1'`，转换器先做数值归一化（`is_numeric` → int）再解析——不走归一化会静默取不到 case
- **非法值**：读取或写入遇到不存在的值 / 名（如库里存了 `'deleted'` 但枚举已删除该 case）抛 `InvalidArgumentException`（消息含值、枚举类型与列名）——不返回 null 掩盖数据不一致
- **null 与空串**：读取时返回 null（可空属性）；写入 null 由 SQL NULL 处理（转换器不介入）

自定义枚举转换策略（如需要 ORDINAL 存储）：覆盖注册表里 `\UnitEnum::class` 键的转换器（见[配置指南](configuration)的注册示例）。

## 自定义转换器

```php
<?php

declare(strict_types=1);

namespace App\Db;

use kuiper\db\converter\AttributeConverterInterface;
use kuiper\db\metadata\ColumnInterface;

class MoneyConverter implements AttributeConverterInterface
{
    public function convertToDatabaseColumn(mixed $attribute, ColumnInterface $column): mixed
    {
        assert($attribute instanceof Money);

        return json_encode(
            ['amount' => $attribute->getAmount(), 'currency' => $attribute->getCurrency()],
            JSON_THROW_ON_ERROR
        );  // {"amount":100,"currency":"CNY"}
    }

    public function convertToEntityAttribute(mixed $dbData, ColumnInterface $column): mixed
    {
        if (null === $dbData) {
            return null;
        }

        return Money::fromJson((string) $dbData);
    }
}
```

注册与引用：

```php
<?php

declare(strict_types=1);

// 注册：见配置指南的 attributeConverterRegistry 覆盖示例
$registry->register(MoneyConverter::class, new MoneyConverter());

// 实体属性引用
use kuiper\db\attribute\Convert;

#[Convert(MoneyConverter::class)]
private Money $balance;
```

`#[Convert]` 的参数是注册表的**键**（推荐用转换器类名，与内置转换器的类名键一致）。转换器必须先注册再解析实体——注册缺失在元数据解析期（首次使用仓储）抛 `MetaModelException`。

## 相关页面

- [配置指南](configuration) - 注册表 bean 的覆盖方式
- [CRUD 仓储](crud-repository) - 属性注解与嵌入对象
