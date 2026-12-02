# 事件与可观测

## 概述

kuiper/db 的可观测性建立在事件之上：`Connection` 与 `Statement` 在连接、SQL 执行的关键节点分发事件，日志监听器（`LogStatementQuery`）、OpenTelemetry 埋点（`TraceDbQuery`）、分片建表监听器（`AutoCreateShardTable`）都以监听器形式挂载。SQL 错误统一经 `PdoExceptionTranslator` 翻译为领域异常。

## 事件清单

`kuiper\db\event` 下的全部事件：

| 事件 | 分发时机 | 说明 |
|------|----------|------|
| `ConnectedEvent` | 连接建立后 | 携带 `Connection` |
| `DisconnectedEvent` | 连接断开后 | 携带 `Connection` |
| `TimedOutEvent` | 连接超时 | 携带 `Connection` |
| `SqlPreparedEvent` | 语句 **prepare 成功后**（`PDO::prepare()` 返回后） | 携带查询语句字符串 |
| `SqlQueriedEvent` | `Connection::query()` 成功后 | 携带 SQL 与 `query()` 的实参（fetch mode 等，**不是绑定参数**——`PDO::query()` 不做参数绑定；`getParams()` 已废弃，请用 `getArgs()`） |
| `SqlExecutedEvent` | `Connection::exec()` 成功后 | 携带 SQL |
| `StatementQueriedEvent` | **每次 Statement 执行后**（成功或失败） | 成功：携带 Statement；失败：同时携带 `\PDOException`。实现了 `StoppableEventInterface` |
| `ShardTableNotExistEvent` | 分片表不存在（SQLSTATE `42S02`） | 见[分片](sharding)的表不存在事件一节 |

监听器写法见[事件模块](/modules/event/)——实现 `EventListenerInterface` 并标 `#[EventListener]`，或注册到 `application.listeners` 配置。

## SQL 日志（LogStatementQuery）

`application.database.logging` 配置为 true（或环境变量 `DB_LOGGING=true`）时，`DbConfiguration` 注册 `LogStatementQuery` 监听器，订阅 `StatementQueriedEvent` 记录每条执行的 SQL 与耗时。

::: warning 绑定参数只记录数量，不记录明文
日志上下文里只有 `params_count`（绑定参数个数），**不含绑定参数的值**——源码注释说明绑定参数可能含口令/令牌，默认只记数量以避免明文落盘。
:::

日志器按类名创建（`LoggerFactoryInterface`），级别过滤遵循[日志模块](/modules/logger/)的命名空间配置。日志级别随执行结果变化：失败记 `error`，成功但耗时超过 1 秒记 `warning`，其余记 `debug`；SQL 超过 500 字符会被截断。

## OpenTelemetry 埋点（TraceDbQuery）

安装 `kuiper/otel` 且 `OTEL_ENABLED=true`（字符串严格比较），并且 `OTEL_INSTRUMENTATION_DB_ENABLED` 为 `'true'`（同样是字符串严格比较，默认值即 `'true'`）时：

- `TraceDbQuery` bean 注册（无 otel 时整个 bean 不注册，db 包不硬依赖 otel）
- `DbConfiguration` 把 `TraceDbQuery` 追加到 `application.listeners`

`TraceDbQuery` 订阅 `StatementQueriedEvent`，按语句执行创建 DB span：记录语句与耗时；执行失败（事件携带异常）时标注错误类型属性。埋点细节见[可观测性模块](/modules/otel/)。

## 异常翻译（PdoExceptionTranslator）

`Connection` 与 `Statement` 执行 SQL 时捕获 `PDOException`，经 `PdoExceptionTranslator::translate()` 翻译（无法识别时原样抛出）：

| 错误 | 识别依据 | 领域异常 |
|------|----------|----------|
| 完整性约束冲突（唯一键、外键等） | SQLSTATE `23000`（`SqlState::INTEGRITY_CONSTRAINT_VIOLATION`） | `DataIntegrityViolationException` |
| 死锁 / 锁等待超时 | SQLSTATE `40001`（`TRANSACTION_DEADLOCK`），或驱动错误码 1205（`ER_LOCK_WAIT_TIMEOUT`）/ 1213（`ER_LOCK_DEADLOCK`） | `DeadlockException` |

异常体系（`kuiper\db\exception`，全部实现 `Exception` 标记接口）：

```text
RuntimeException
├── DataAccessException                （abstract）
│   ├── TransientDataAccessException   （abstract，瞬时错误，可重试）
│   │   └── DeadlockException
│   └── NonTransientDataAccessException（abstract）
│       ├── DataIntegrityViolationException
│       └── ExecutionFailException     （语句执行失败，含 SQL 上下文）
├── ConfigurationException             （配置错误，不在 DataAccessException 体系内）
└── MetaModelException                 （实体元数据解析错误，同上）
```

业务代码按领域异常而不是 SQLSTATE 编写容错逻辑：

```php
<?php

declare(strict_types=1);

use kuiper\db\exception\DataIntegrityViolationException;
use kuiper\db\exception\DeadlockException;

try {
    $userRepository->insert($user);
} catch (DataIntegrityViolationException $e) {
    // 唯一键冲突：通常是重复注册
} catch (DeadlockException $e) {
    // 死锁：在新事务中重试
    $transactionManager->transaction(function () use ($user, $userRepository): void {
        $userRepository->insert($user);
    });
}
```

## 连接丢失自动重试

`Statement` 执行遇到连接丢失类错误（驱动错误码 2006 `CR_SERVER_GONE_ERROR` / 2013 `CR_SERVER_LOST`，`ErrorCode::isRetryable()`）时：断开重连后**自动重试一次**。重试仍失败才走异常翻译与事件分发。连接超时分发 `TimedOutEvent`，连接重建后分发 `ConnectedEvent`。

## 事件时序

```mermaid
sequenceDiagram
    participant App as 业务/仓储
    participant S as Statement
    participant C as Connection
    participant D as 事件分发器
    participant T as PdoExceptionTranslator

    App->>S: execute()/query()
    S->>C: prepare(SQL)
    C->>D: SqlPreparedEvent（prepare 成功后）
    S->>C: 执行 + 绑定参数
    alt 执行成功
        C-->>S: 结果
        S->>D: StatementQueriedEvent（无异常）
    else 执行失败（连接丢失 2006/2013）
        C->>C: 断开重连
        S->>C: 重试一次
    else 执行失败（其他）
        S->>D: StatementQueriedEvent（携带 PDOException）
        S->>T: translate(PDOException)
        T-->>App: 领域异常（DataAccessException 体系）
    end
```

**流程说明**：

1. **每次执行一个事件**: `StatementQueriedEvent` 是日志与埋点的统一入口
2. **失败也分发**: 失败路径先分发（携带异常）再翻译抛出——埋点能看到失败 SQL
3. **连接丢失单次重试**: 只对驱动连接丢失码重试，其他错误直接翻译抛出

## 相关页面

- [配置指南](configuration) - DB_LOGGING / OTEL 开关
- [分片](sharding) - ShardTableNotExistEvent
- [事件模块](/modules/event/) - 监听器写法
- [可观测性模块](/modules/otel/) - span 与指标
