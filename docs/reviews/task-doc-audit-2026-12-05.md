# kuiper/task 模块文档审校报告（2026-12-05）

审校对象：`docs/modules/task/index.md`（414 → 493 行）
分支：`wenbinye/task-docs`（自 `wenbinye/task-p1` 切出）
核实依据：`task/src/` 全量源码 + `runtime/src/SwooleHttpRunner.php` + `task/composer.json`

## 一、改动清单（仅文档，未改任何运行时代码）

| # | 位置 | 改动 |
|---|---|---|
| 1 | 安装节 | 依赖列表补全为 require 全量（补 `kuiper/helper`、`kuiper/logger`） |
| 2 | 快速开始·投递示例 | 演示 `TaskHandle` 返回值用法：`$handle` / `$delayed` 区分命名，消除原「赋值后未用」；新增 `QueueStatInterface` instanceof 探测 + `stat()` 查询示例 |
| 3 | 快速开始·PutOptions 表 | 补驱动默认值：`priority` null → beanstalkd `1024`；`ttr` null → beanstalkd `60` 秒 |
| 4 | 能力声明 | 降级示例扩展为 `delay` + `priority` 两层探测（原仅 delay 三元式） |
| 5 | 能力矩阵 | 「RetryException 重试」swoole 列「✗（吞异常）」→「✗（记录后丢弃）」；「毒任务兜底」swoole 列「记日志丢弃」→「记录后丢弃」（术语统一） |
| 6 | 重试节 | `RetryException` 示例补 `use` 语句（可复制可跑） |
| 7 | beanstalkd 驱动节 | 新增「运维观察」段：就绪日志 / retry warning / buried error + kick 恢复指引；修「）； 」多余空格 |
| 8 | 进程文件驱动节 | 新增「运维观察（task-worker 日志）」小节；补 ext-pcntl 缺失后果（SIGTERM 直接终止、批次回收重投、任务重复执行一次）；`TASK_QUEUE_PATH` 覆盖优先级明确（env > 配置键） |
| 9 | 队列文件协议 | 行格式细节（`base64(serialize(StoredTask))` 信封）移出正文 → 文末附录；正文保留运维排查所需的三文件语义 + rename 抢占 |
| 10 | 驱动选择配置表 | `SWOOLE_WORKER_NUM`/`SWOOLE_HOST`/`SWOOLE_PORT` 标注 runtime 归属；`SWOOLE_TASK_WORKER_NUM` 补「0 = 不注册任何容器定义」；`TASK_BEANSTALK_TUBE` 补 put 期覆盖说明 |
| 11 | 启动钩子示例 | 补 `private static bool $started = false;`（原示例复制即语法错误） |
| 12 | 文末新增 | 「实现细节（维护者）」附录 `{#task-internals}`：行格式 / beanstalkd payload / rename 抢占机制 / 三配置类互补装配 |

## 二、核实对照表（文档值 vs 代码值，逐项 file:line）

### 配置键与默认值

| 文档值 | 代码值 | 结论 |
|---|---|---|
| `TASK_DRIVER` 合法值 `file`/`swoole`/`beanstalkd`；非法值装配期报错；`swoole` 要求 `SERVER_MODE=swoole` | `task/src/TaskDrivers.php:37-41,63-72` | ✓ |
| 自动选择：swoole+worker>0 → swoole，否则 file | `TaskDrivers.php:75-80` | ✓ |
| `SWOOLE_TASK_WORKER_NUM` 默认 0；0 = 零定义 | `task/src/TaskConfiguration.php:57,61-64` | ✓ |
| `TASK_QUEUE_PATH` 默认 `{base_path}/runtime/task-queue`；env 优先于配置键 | `task/src/FileTaskConfiguration.php:116-126` | ✓ |
| `TASK_POLL_INTERVAL` 默认 1 | `task/src/command/TaskWorkerCommand.php:59,104-112` | ✓ |
| `TASK_BEANSTALK_HOST` 默认 `127.0.0.1` | `task/src/BeanstalkTaskConfiguration.php:58,130-138` | ✓ |
| `TASK_BEANSTALK_PORT` 默认 `11300` | `BeanstalkTaskConfiguration.php:63,140-148` | ✓ |
| `TASK_BEANSTALK_TUBE` 默认 `default` | `BeanstalkTaskConfiguration.php:68,150-158` | ✓ |
| `SWOOLE_WORKER_NUM` 默认 4 / `SWOOLE_HOST` 0.0.0.0 / `SWOOLE_PORT` 8080 | `runtime/src/SwooleHttpRunner.php:79-87` | ✓ |
| beanstalkd 连接为 host/port/tube 三 env，无 DSN 形态 | `BeanstalkQueue.php:47`（构造签名）+ `BeanstalkTaskConfiguration.php:101-107` | ✓（文档只写 env 形态，正确） |

### PutOptions 字段（`task/src/PutOptions.php:34-67`）

| 字段 | 文档 | 代码 | 结论 |
|---|---|---|---|
| `delay` | int 默认 0 | `int $delay = 0`（:40） | ✓ |
| `priority` | ?int 默认 null；null → 驱动默认（beanstalkd 1024） | `?int $priority = null`（:45）；`BeanstalkQueue.php:62,97` | ✓ |
| `tube` | string 默认 `'default'` | `string $tube = DEFAULT_TUBE`（:51,32） | ✓ |
| `ttr` | ?int 默认 null；null → 驱动默认（beanstalkd 60s） | `?int $ttr = null`（:57）；`BeanstalkQueue.php:67,99` | ✓ |
| `onFinish` | 仅 swoole | `mixed $onFinish = null`（:65）；`Queue.php:48,61` | ✓ |

### 能力位矩阵（逐格对照）

| 能力位 | swoole | file | beanstalkd | 代码依据 |
|---|---|---|---|---|
| `delay` | ✗ | ✓ | ✓ | `Queue.php:56` / `FileQueue.php:123` / `BeanstalkQueue.php:109` |
| `priority` | ✗ | ✗ | ✓ | `Queue.php:57` / `FileQueue.php:124` / `BeanstalkQueue.php:110` |
| `tube` | ✗ | ✗ | ✓ | `Queue.php:58` / `FileQueue.php:125` / `BeanstalkQueue.php:111` |
| `ttr` | ✗ | ✗ | ✓ | `Queue.php:59` / `FileQueue.php:126` / `BeanstalkQueue.php:112` |
| `stat` | ✗ | ✗ | ✓ | `Queue.php:60` / `FileQueue.php:127` / `BeanstalkQueue.php:113` |
| `onFinish` | ✓ | ✗ | ✗ | `Queue.php:61` / `FileQueue.php:128` / `BeanstalkQueue.php:114` |

### 行为语义

| 文档断言 | 代码依据 | 结论 |
|---|---|---|
| RetryException 默认 60s / 3 次 | `task/src/exception/RetryException.php:35,39` | ✓ |
| beanstalkd release 退避、超限 bury、人工 kick | `BeanstalkQueue.php:187-208` | ✓ |
| file attempts 计数、超限落失败队列 | `FileQueue.php:252-271` | ✓ |
| 失败队列文件 `queue.txt.failed` / processing / queue.txt | `FileQueue.php:65-69` | ✓ |
| swoole 消费端异常「记录后丢弃」（无重试语义） | `task/src/SwooleTaskServerExtension.php:86-94` | ✓（原矩阵措辞「吞异常」已修） |
| tube 隔离：watch 配置 tube、显式 ignore default | `BeanstalkQueue.php:244-259` | ✓ |
| 优雅退出处理完当前任务再停；ext-pcntl 缺失仅 warning + 直接终止 | `TaskWorkerCommand.php:118-132` | ✓ |
| file 崩溃恢复：批次完才删 processing；残留回收重投 | `FileQueue.php:193-196,277+` | ✓ |
| file 去重（同批 serialize 一致只处理一次） | `FileQueue.php:164` | ✓ |
| pheanstalk 为 suggest ^5.0；显式启用缺失时装配期抛异常 | `task/composer.json:35,40`；`BeanstalkTaskConfiguration.php:75-77` | ✓ |
| 未装 ext-swoole 时 TaskConfiguration 整体跳过 | `TaskConfiguration.php:49`（`#[ConditionalOnClass]`） | ✓ |
| beanstalkd 驱动无 SERVER_MODE 约束 | `TaskDrivers.php:27-29,63-73`（仅 swoole 分支校验 SERVER_MODE） | ✓ |

## 三、发现的文档错误清单（均已修）

1. **能力矩阵「吞异常」措辞错误**：swoole 消费端实际是 catch 后记 error 日志丢弃（`SwooleTaskServerExtension.php:86-94`），与「进阶语义」节「dispatch() 不再吞噬异常……捕获记录后丢弃」自相矛盾 → 改「记录后丢弃」。
2. **RetryException 示例缺 use**（不可复制）。
3. **启动钩子示例缺 `self::$started` 声明**（复制即语法错误）。
4. **`TASK_QUEUE_PATH` 覆盖优先级缺失**：env 优先于 `application.task.queue_path`（`FileTaskConfiguration.php:116-123`）。
5. **PutOptions 表缺驱动默认值**（priority 1024 / ttr 60s）。
6. **安装节依赖列表不全**（缺 `kuiper/helper`、`kuiper/logger`，对照 `task/composer.json:24-28`）。
7. **术语不统一**：能力矩阵内「记日志丢弃」vs「吞异常」vs 正文「记录后丢弃」三种说法 → 统一。
8. beanstalkd 节一处多余空格（排版）。

## 四、锚点与示例验证

- **疑点核查**：`#能力声明-capabilities` 引用曾疑似失效（全角括号标题）。用 vitepress 1.6 的 slugify 原版算法实测（`normalize("NFKD")` 将全角括号兼容分解为半角再转连字符）：`能力声明（capabilities）` → `能力声明-capabilities`——**原锚点有效，未改动**；此前的「失效」判断撤回。实测脚本证据：`docs/.vitepress/dist/modules/runtime/index.html` 中 `### 多应用入口（HTTP + CLI）` 生成 `id="多应用入口-http-cli"`，与算法推演一致。
- **新增附录**采用显式锚点 `{#task-internals}`（同迁移指南 `{#background-tasks}` 先例）。
- **构建验证**：`npx vitepress build` exit 0；task 页 `id`/`href` 全集比对**无死链**（`task-internals`、`能力声明-capabilities`、`重试与毒任务兜底` 均 id=1/href 配对）。
- 示例 use 语句已齐全（task 侧）；web 侧类型（`AbstractController`/`ResponseInterface`）按文档惯例省略。

## 五、迁移指南与 API 文档联动

- 三驱动路径表（`docs/guide/migration-v0.9.md:418-423`）与组件文档驱动选择矩阵一致 ✓；
- 依赖表（:481）与 `task/composer.json` require（runtime/symfony/console）+ suggest（pheanstalk/ext-pcntl/ext-swoole）一致 ✓；
- **docs/api 无需重生成**：`task/src/` 最后代码提交 `4471d56f` 早于 API 重生成提交 `265a9139`，此后无代码变更；`docs/api/{interfaces,exceptions,attributes}.md` 已含 task 全部接口（6 个）/异常（3 个）/属性（TaskProcessor）✓。

## 六、验证结果

- **docs build**：`npx vitepress build` exit 0；task 页锚点死链扫描无死链；
- 文档改动不触碰任何 PHP 文件；phpunit / phpstan 详细结果见下方补记。

### phpunit 结果补记

- **phpunit 全量（unit + integration，DB/Redis 容器环境）**：**4323 / 4323 tests, OK**
  （Assertions 12240、Warnings 8、Deprecations 1+94、Skipped 124，exit 0，用时 3m10s）——
  与任务基线 4323 完全一致，文档改动对运行时行为零影响；
- **phpunit unit 单独基线**（改动中途跑）：3910 tests OK；
- **phpstan（lint）**：`composer test` 在 lint 阶段失败——`http-client/src/HttpRpcExecutorFactory.php:146,162`
  报 3 个 `cast.string`（Cannot cast mixed to string）。**分支既有问题、与本任务无关**：
  该文件未被本分支改动（git status 干净，最近提交 `6c284936`），HEAD 状态即报错。
  phpunit 结论以单独全量跑为准。
