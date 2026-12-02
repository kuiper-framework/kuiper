# 数据库配置

## 概述

数据库配置集中在 `application.database` 配置节，由 `DbConfiguration` 装配。配置类以 `#[ConditionalOnClass(QueryFactory::class)]` 声明条件装配——项目没有安装 `aura/sqlquery` 时整个 db 模块不生效。

`getDefinitions()` 用 `mergeWhenAbsent()` 把默认值合并进配置（业务配置里已有的键不会被覆盖）。

## 配置键

`application.database` 全部配置键（`DbConfiguration` 源码逐一核对）：

| 配置键 | 环境变量 | 默认值 | 说明 |
|--------|----------|--------|------|
| `driver` | `DB_DRIVER` | `mysql` | PDO 驱动名，同时决定 aura `QueryFactory` 的方言与 DSN 前缀 |
| `host` | `DB_HOST` | `localhost` | 数据库主机 |
| `port` | `DB_PORT` | `3306` | 端口（整数） |
| `user` | `DB_USER` | 未设置（连接时兜底 `root`） | 用户名 |
| `password` | `DB_PASSWORD` | 未设置（连接时兜底空串） | 密码；`DB_PASSWORD` 未设置时回退读取 `DB_PASS` |
| `name` | `DB_NAME` | 未设置（DSN 构建时兜底 `test`） | 数据库名 |
| `charset` | `DB_CHARSET` | `utf8mb4` | 连接字符集 |
| `table_prefix` | `DB_TABLE_PREFIX` | 未设置 | 全局表名前缀，交给 `NamingStrategy`（见下文） |
| `logging` | `DB_LOGGING` | `false` | **严格字面量**：环境变量值是字符串 `'true'` 才开启；开启后注册 `LogStatementQuery` 监听器记录 SQL 日志 |

### DSN 构建规则

`Connection` 的 DSN 由上述键拼装：

```text
{driver}:dbname={name};host={host};port={port};charset={charset}
```

`charset` 键存在时才拼进 DSN。驱动方言由 `driver` 决定，`QueryFactory` 按它生成对应语法的 SQL。

### 条件装配的 bean

| Bean | 条件 | 实现 |
|------|------|------|
| `connectionPool` | 无 `Swoole\Coroutine\Channel` 类 | `SingleConnectionPool`（单连接，非协程环境） |
| `swooleConnectionPool` | 有 Swoole（`Channel` 类存在） | `ConnectionPool`（池名 `db`，经 [Swoole PoolFactory](/modules/swoole/connection-pool)） |
| `dateTimeFactory` | 无 Carbon 类 | `DateTimeFactory`（`stringToTime()` 返回原生 `\DateTimeImmutable`） |
| `carbonDateTimeFactory` | 有 Carbon 类 | `CarbonDateTimeFactory`（继承 `DateTimeFactory`，`stringToTime()` 返回 `\Carbon\CarbonImmutable`） |
| `logQueryEventListener` | `application.database.logging` 为 true | `LogStatementQuery`（SQL 日志） |
| `traceDbQuery` | 有 `kuiper\otel\Telemetry` 类 | `TraceDbQuery`（OTel 埋点，见[事件与可观测](events-and-observability)） |

固定注册的服务：`QueryBuilderInterface`（→ `QueryBuilder`）、`MetaModelFactoryInterface`（→ `MetaModelFactory`）、`TransactionManagerInterface`（→ `PooledTransactionManager`，见[事务](transactions)）、`AttributeConverterRegistry`（默认转换器全集，见[类型转换](converters)）、`NamingStrategyInterface`、`QueryFactory`、`ConnectionInterface`。

## 表名前缀与命名策略

`NamingStrategy` 接收 `application.database.table_prefix` 前缀：

- **表名**: `#[Table]` 注解值优先；否则实体类短名蛇形转换；前缀拼在最前（如前缀 `app_`、实体 `UserOrder` → `app_user_order`）
- **列名**: `#[Column]` 注解值优先；否则属性名蛇形转换（`userName` → `user_name`）

需要自定义策略时覆盖 `namingStrategy` bean（实现 `NamingStrategyInterface`）。

## 转换器注册

`AttributeConverterRegistry` 是转换器注册表，`DbConfiguration` 用 `createDefault()` 构建内置全集（bool / int / string / float / JSON / Joiner / 枚举 / 日期时间）。业务自定义转换器需要注册进注册表才能被查找——用 `#[Bean]` 方法**覆盖** `attributeConverterRegistry` bean（方法名对应的 bean 即返回类型 `AttributeConverterRegistry`，与原 bean 同名覆盖），在默认全集之上追加：

```php
<?php

declare(strict_types=1);

use kuiper\db\DateTimeFactoryInterface;
use kuiper\db\converter\AttributeConverterRegistry;
use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Configuration;

#[Configuration]
class MyDbConfiguration
{
    #[Bean]
    public function attributeConverterRegistry(DateTimeFactoryInterface $dateTimeFactory): AttributeConverterRegistry
    {
        $registry = AttributeConverterRegistry::createDefault($dateTimeFactory);
        // 键：按属性类型（列类型名）或 #[Convert] 注解指定的类名查找
        $registry->register(MoneyConverter::class, new MoneyConverter());

        return $registry;
    }
}
```

转换器查找规则与自定义实现详见[类型转换](converters)。

## OpenTelemetry 埋点开关

安装了 `kuiper/otel` 且满足以下条件时，`DbConfiguration` 会把 `TraceDbQuery` 监听器追加到 `application.listeners`：

1. `OTEL_ENABLED=true`（**字符串严格比较**）
2. `OTEL_INSTRUMENTATION_DB_ENABLED` 为 `'true'`（字符串严格比较，默认值就是 `'true'`；设为 `'1'` / `'yes'` 反而不会开启）

未安装 otel 时埋点 bean 与监听器都不注册，db 包不硬依赖 otel。详见[事件与可观测](events-and-observability)。

## 相关页面

- [概述](index) - 模块用法
- [事务](transactions) - 事务边界与池化
- [事件与可观测](events-and-observability) - SQL 日志与埋点
