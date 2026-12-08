# task 驱动实现按目录聚合迁移报告（2026-12-06）

> 分支：`wenbinye/task-driver-dirs`（自 `wenbinye/task-stat-fix` 切出）
> 方案：A——按驱动聚合目录；接口与通用类留顶层。命名空间重组属零破坏窗口（未发版）。

## 一、迁移映射表（11 个类，全部纯移动 + 命名空间更新，语义零变更）

| 旧位置（`kuiper\task\`） | 新位置 | 新命名空间 |
|---|---|---|
| `BeanstalkQueue` | `task/src/beanstalk/BeanstalkQueue.php` | `kuiper\task\beanstalk\BeanstalkQueue` |
| `BeanstalkTaskConfiguration` | `task/src/beanstalk/BeanstalkTaskConfiguration.php` | `kuiper\task\beanstalk\BeanstalkTaskConfiguration` |
| `DbQueue` | `task/src/db/DbQueue.php` | `kuiper\task\db\DbQueue` |
| `DbTaskConfiguration` | `task/src/db/DbTaskConfiguration.php` | `kuiper\task\db\DbTaskConfiguration` |
| `RedisQueue` | `task/src/redis/RedisQueue.php` | `kuiper\task\redis\RedisQueue` |
| `RedisTaskConfiguration` | `task/src/redis/RedisTaskConfiguration.php` | `kuiper\task\redis\RedisTaskConfiguration` |
| `FileQueue` | `task/src/file/FileQueue.php` | `kuiper\task\file\FileQueue` |
| `FileTaskConfiguration` | `task/src/file/FileTaskConfiguration.php` | `kuiper\task\file\FileTaskConfiguration` |
| `Queue`（swoole 队列） | `task/src/swoole/Queue.php` | `kuiper\task\swoole\Queue` |
| `SwooleTaskServerExtension` | `task/src/swoole/SwooleTaskServerExtension.php` | `kuiper\task\swoole\SwooleTaskServerExtension` |
| `SwooleServerRegistry` | `task/src/swoole/SwooleServerRegistry.php` | `kuiper\task\swoole\SwooleServerRegistry` |

留顶层（19 类）：冻结接口七文件（`QueueInterface` / `ConsumerInterface` / `QueueStatInterface` /
`PutOptions` / `TaskHandle` / `TaskCapabilities` / `exception\RetryException`）、其余值对象
（`TaskStat`）、任务侧（`TaskInterface` / `AbstractTask` / `TaskEvent*` / `TaskEventListener`）、
分发侧（`ProcessorInterface` / `CallbackProcessor` / `DispatcherInterface` / `StoredTask`）、
通用（`AbstractQueue` / `TaskDrivers` / `TaskConfiguration`）、以及子目录
`attribute/` `event/` `exception/` `command/` `consumer/` `telemetry/`。
beanstalk 既有 7 支持类位置不变（`BeanstalkConsumerFactory` / `EndpointResolverInterface` /
`FailRetry` / `InfrastructureError` / `JobIdCodec` / `RoutedJobId` / `SrvEndpointResolver`）。

## 二、command 归属判断

`TaskCleanupCommand` 虽与 db 驱动强绑定（`kick` 分支消费 `DbQueue` 具体类、docblock 指向
`DbTaskConfiguration`），但**留在 `command/`**，理由（按引用面）：

1. 命令注册走 component-scan 前缀 `kuiper\task\command\`（task/composer.json 的
   `extra.kuiper.component-scan`）——移入 `db/` 后该前缀扫不到它，必须扩扫描命名空间到
   `kuiper\task\db\`，扫描面无谓扩大；
2. 注册方是 `DbTaskConfiguration` 显式 `use` + Bean 注册，移动只需改一处 use，收益仅目录
   语义；而组件扫描约定的破坏成本更高；
3. `TaskWorkerCommand` / `TaskPoolWorkerCommand` 是跨驱动通用命令，必须留 `command/`，
   三命令同目录便于检索。

## 三、引用面清单（全量更新的文件）

### 框架装配清单（2 处，漏改即静默失效）
- `task/composer.json` `extra.kuiper.configuration`：4 个驱动配置类 FQN
- 根 `composer.json` `extra.kuiper.configuration`：同上 4 个 FQN

### src 引用（8 文件）
- `task/src/TaskConfiguration.php`：+use swoole\Queue / SwooleServerRegistry / SwooleTaskServerExtension
- `task/src/attribute/TaskProcessor.php`：docblock `Queue::getProcessor` 改 FQN
- `task/src/beanstalk/BeanstalkConsumerFactory.php`：删旧 use（迁移后同命名空间）
- `task/src/beanstalk/JobIdCodec.php`、`EndpointResolverInterface.php`：docblock @see 改 FQN
- `task/src/command/TaskCleanupCommand.php`：use + docblock 改 `kuiper\task\db\*`
- `task/src/consumer/TaskPoolConfiguration.php`：use 改 `kuiper\task\beanstalk\BeanstalkTaskConfiguration`

### 测试（16 文件）
15 个短名引用测试补 use 指向新命名空间 + `consumer/TaskPoolWorkerForkTest.php` use 行更新。
含 e2e：`task/tests/e2e/fixture/src/container.php`、
`task/tests/e2e/fixture-process/src/container.php`（配置类 FQN 直引更新）。

### 迁移文件自身（11 文件）
namespace 声明改写 + 补齐对顶层保留类的 use（tokenizer 扫描精确清单，共 +68 行 use）；
`BeanstalkTaskConfiguration` docblock 跨命名空间 `{@see FileTaskConfiguration}` 改 FQN。

### 文档
- `docs/modules/task/index.md`：架构图驱动节点、装配结构段、API 引用、文件路径引用更新；
  日志前缀 `[BeanstalkQueue]` 等为消息文本硬编码（代码未动），保持不变
- `docs/api/`：重生成，内容零变化（迁移的 11 个类均为 class，无 interface/exception/attribute）
- `CLAUDE.md`：无类路径引用，无需更新

## 四、验证数据

（验证命令与输出在提交前全部实测。）

### 冻结七文件 diff=0

```
$ git diff HEAD -- task/src/QueueInterface.php task/src/ConsumerInterface.php \
    task/src/QueueStatInterface.php task/src/PutOptions.php task/src/TaskHandle.php \
    task/src/TaskCapabilities.php task/src/exception/RetryException.php
（无输出，diff=0）
```

### 全量 phpunit 对照 4500 基线

跑法：`vendor/bin/phpunit`（不带 `--testsuite`，unit 4087 + integration 413；MySQL 8 /
PostgreSQL / Redis 集成容器为本机 23306 / 25432 / 26379）。

| 指标 | 基线（`wenbinye/task-stat-fix`） | 迁移后 | 结论 |
|---|---|---|---|
| Tests | 4500 | **4500** | 用例数零变化（纯移动不减用例） |
| Warnings | 8 | **8** | 零变化 |
| Deprecations | 1 | **1** | 零变化 |
| PHPUnit Deprecations | 94 | **94** | 零变化 |
| Skipped | 124 | **124** | 零变化 |

```
OK, but there were issues!
Tests: 4500, Assertions: 12883, Warnings: 8, Deprecations: 1, PHPUnit Deprecations: 94, Skipped: 124.
```

### 静态检查

- phpstan（level 9，全仓）：3 errors，全部位于 `cache/src/invalidation/InvalidationSubscriber.php:68`
  与 `http-client/src/HttpRpcExecutorFactory.php:146,162`——基线已有（本次改动集不触碰这两个包），
  **零新增**
- php-cs-fixer：`--dry-run` 0 待修（迁移插入的 use 已由 ordered_imports 排序）
- `composer validate`：根与 task 包均 valid；`tools/bin/composer-json-fixer --check` 通过
- VitePress build：成功；`docs/modules/task/index.md` 唯一页内锚点 `#task-internals`
  在 dist 产物中有对应 `id`，无死链

## 五、回滚方式

单一 commit，`git revert <sha>` 即可整体回滚（无数据/集群副作用）。
