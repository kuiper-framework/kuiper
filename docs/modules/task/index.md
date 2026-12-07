# Task（后台任务）

## 概述

后台任务组件：任务对象经队列投递到独立进程执行，与 HTTP worker 隔离——
慢任务不再阻塞请求。同一套任务 API（`QueueInterface` / `ProcessorInterface` /
`#[TaskProcessor]`）配多种队列驱动，按环境选择：

| 驱动 | 消费进程 | 生效条件 |
|---|---|---|
| swoole task 队列 | Swoole task worker 进程 | `SERVER_MODE=swoole` 且 `SWOOLE_TASK_WORKER_NUM>0` |
| 进程文件队列（默认） | `console task-worker` 常驻命令 | 其余一切（php / frankenphp 模式、或 swoole 未启用 task worker） |
| beanstalkd 队列 | `console task-worker` 常驻命令 | `TASK_DRIVER=beanstalkd`（需安装 `pda/pheanstalk`） |
| db 队列（MySQL 8） | `console task-worker` 常驻命令 | `TASK_DRIVER=db`（需安装 `kuiper/db`，任务落应用自有数据库表） |
| redis 队列 | `console task-worker` 常驻命令 | `TASK_DRIVER=redis`（需 `ext-redis` 或 `predis/predis` 二选一） |

env `TASK_DRIVER=file|swoole|beanstalkd|db|redis` 可显式指定（非法值、以及
`swoole` 搭配非 swoole 模式、`beanstalkd` / `db` / `redis` 各自搭配缺失的
驱动依赖，都会在装配期直接报错）。

接口按 **capability 路线**设计：投递选项 `PutOptions` 覆盖 delay /
priority / tube / ttr / onFinish 全部语义，各驱动经 `capabilities()`
声明支持的能力位；能力错配（如文件驱动 + `priority`）在 put() 期
显式抛 `UnsupportedCapabilityException`，应用可探测能力写降级逻辑
（见[能力声明](#能力声明-capabilities)）。

组件从 v0.8 的 `kuiper\swoole\task\*` 体系恢复，调度语义与 v0.8 一致，
装配方式改为 v0.9 的可选组件模式。

## 安装

```bash
composer require kuiper/task
```

自动带入 `kuiper/runtime`（服务器扩展点接口）、`kuiper/di`、`kuiper/event`、
`kuiper/helper`、`kuiper/logger`（均已在 `composer.json` 的 require 声明）。
swoole task worker 驱动需要 **ext-swoole**；进程文件驱动无扩展要求
（`task-worker` 命令的优雅退出需要 **ext-pcntl**）。

## 架构设计

任务体系分三层：**投递端 API**（业务代码只依赖接口，不感知驱动）、
**驱动层**（五后端实现，装配期按环境选择其一）、**消费端**（独立进程，
与投递进程隔离）：

```mermaid
flowchart TD
    subgraph produce["投递端（应用进程：HTTP worker / 控制器 / 服务层）"]
        PUT["QueueInterface::put(task, ?PutOptions)"]
    end

    subgraph drivers["驱动层（TASK_DRIVER / SERVER_MODE 装配期选择，capabilities() 声明能力位）"]
        SW["swoole 驱动<br/>TaskConfiguration"]
        FL["file 驱动（默认）<br/>file\\FileTaskConfiguration"]
        BS["beanstalkd 驱动<br/>beanstalk\\BeanstalkTaskConfiguration"]
        DB["db 驱动<br/>db\\DbTaskConfiguration"]
        RD["redis 驱动<br/>redis\\RedisTaskConfiguration"]
    end

    subgraph store["任务存储 / 通道"]
        IPC["Swoole task IPC<br/>（进程内通道）"]
        QF["queue.txt<br/>+ processing / failed"]
        BQ[("beanstalkd<br/>job 队列")]
        DQ[("MySQL 8<br/>kuiper_task 表")]
        RQ[("Redis<br/>LIST + ZSET + HASH")]
    end

    subgraph consume["消费端（独立进程）"]
        STW["Swoole task worker<br/>（SwooleHttpRunner 创建）"]
        TW["console task-worker<br/>常驻命令"]
        TWP["console task-worker-pool<br/>master + fork worker<br/>（beanstalkd 多实例编排）"]
    end

    PROC["ProcessorInterface 分发<br/>（#[TaskProcessor] 三档解析）"]

    PUT --> SW
    PUT --> FL
    PUT --> BS
    PUT --> DB
    PUT --> RD
    SW --> IPC --> STW
    FL --> QF --> TW
    BS --> BQ --> TW
    BS --> BQ --> TWP
    DB --> DQ --> TW
    RD --> RQ --> TW
    STW --> PROC
    TW --> PROC
    TWP --> PROC
```

分层的装配关系（对照[实现细节（维护者）](#task-internals)的装配结构）：
五个驱动配置类按 `TaskDrivers::resolve()` 的结果互补装配，任一时刻只有
一个驱动注册 `QueueInterface` bean；投递端代码与处理器代码不感知驱动。

**消费编排与进程生命周期事件的关系**：

- 消费进程统一走「消费循环 + 队列轮询 / 阻塞 reserve」：swoole task
  worker 由 `SwooleHttpRunner` 随服务器创建；其余四驱动由
  `console task-worker` 常驻命令消费（beanstalkd 多实例生产形态用
  `task-worker-pool` 编排 master + fork worker）；
- 进程生命周期事件由消费端宿主分发：swoole 模式下 `SwooleHttpRunner` 在
  每个 worker（含 task worker）启动 / 停止时分发
  `kuiper\runtime\event\WorkerStartEvent` / `WorkerStopEvent`；文件驱动下
  `task-worker` 命令在启动 / 退出时分发（`workerId=0`、`taskWorker=true`）。
  定时调度（`WorkerStartEvent` 里挂 `Swoole\Timer::tick`）仅 swoole 驱动
  可用——文件驱动进程没有 Swoole 事件循环，见
  [启动钩子事件（定时调度）](#启动钩子事件-定时调度)；
- 失败生命周期事件（`TaskProcessedEvent` / `TaskFailedEvent`）由各消费
  驱动在处置点派发（见[失败生命周期事件](#失败生命周期事件)）；
  `kuiper/otel` 装配后自动接 `TaskTelemetry` 埋点（见
  [任务链路埋点](#任务链路埋点-可选-kuiper-otel)）。

## 快速开始

### 1. 定义任务与处理器

任务是一个普通 DTO（继承 `kuiper\task\AbstractTask`），用
`#[kuiper\task\attribute\TaskProcessor]` 标注处理器：

```php
use kuiper\task\AbstractTask;
use kuiper\task\attribute\TaskProcessor;

#[TaskProcessor(SendMailTaskProcessor::class)]
class SendMailTask extends AbstractTask
{
    public function __construct(
        public readonly string $to,
        public readonly string $body,
    ) {
    }
}
```

处理器实现 `kuiper\task\ProcessorInterface`，在消费进程（task worker 或
task-worker 命令进程）内执行：

```php
use kuiper\task\ProcessorInterface;
use kuiper\task\TaskInterface;

class SendMailTaskProcessor implements ProcessorInterface
{
    public function __construct(private readonly MailerInterface $mailer)
    {
    }

    public function process(TaskInterface $task)
    {
        assert($task instanceof SendMailTask);
        $this->mailer->send($task->to, $task->body);

        return 'sent'; // 返回非 null 时回传给来源 worker（触发 onFinish）
    }
}
```

处理器按标注的类名从容器解析（是普通 bean，可注入依赖）。

### 2. 投递任务

在 HTTP worker 侧（控制器、服务层）注入 `kuiper\task\QueueInterface` 投递：

```php
use kuiper\task\PutOptions;
use kuiper\task\QueueInterface;

class MailController extends AbstractController
{
    public function __construct(private readonly QueueInterface $queue)
    {
    }

    public function send(): ResponseInterface
    {
        // 立即投递：选项缺省即默认投递，返回 TaskHandle（驱动侧任务 id）
        $handle = $this->queue->put(new SendMailTask('a@example.com', 'hi'));

        // 延迟 / 优先级 / 指定队列（能力位不满足且非默认值时 put() 即抛）
        $delayed = $this->queue->put(
            new SendMailTask('a@example.com', 'hi'),
            new PutOptions(delay: 60, priority: 10, tube: 'mail'),
        );

        // put() 时预检处理器：找不到立即抛 TaskProcessorNotFoundException，
        // 任务不会进队列后静默丢弃
    }
}
```

`put(task, ?PutOptions = null): TaskHandle`：选项为 null 等价默认投递
（立即、驱动默认优先级、default tube）。`PutOptions` 字段：

| 字段 | 默认 | 说明 |
|---|---|---|
| `delay` | `0` | 延迟投放秒数（>0 时任务 delay 秒后可被消费） |
| `priority` | `null` | 优先级（数值越小越优先）；null 用驱动默认（beanstalkd `1024`，其余驱动无优先级） |
| `tube` | `'default'` | 队列隔离名；`'default'` 是「未指定」占位，映射到驱动配置的默认队列 |
| `ttr` | `null` | 可见性超时秒数（消费后超过 ttr 未确认视为消费者崩溃，任务重新可见）；null 用驱动默认（beanstalkd `60` 秒） |
| `onFinish` | `null` | 结果回传回调（仅 swoole 驱动） |

返回 `kuiper\task\TaskHandle`，持有驱动侧任务 id（beanstalkd 可路由
编码 id（`e{端点hash}:{jobId}:{payload摘要}`，见[多实例下的任务状态
查询](#多实例下的任务状态查询-stat)）/ swoole taskId / 文件驱动投递
序号）。stat 能力驱动（beanstalkd / db /
redis）的队列 bean 同时实现 `QueueStatInterface`，`instanceof` 探测后即可查询任务状态：

```php
use kuiper\task\QueueStatInterface;

$taskStat = $this->queue instanceof QueueStatInterface
    ? $this->queue->stat($handle)   // ?kuiper\task\TaskStat：state（ready/delayed/reserved/buried）、releases、buries 等
    : null;                          // 其余驱动无状态查询，返回 null
```

投递代码**不感知驱动**：选项驱动不支持且非默认值时 fail-fast（见
[能力声明](#能力声明-capabilities)），同一份投递代码在支持该能力的
驱动下正常工作。

## 能力声明（capabilities）

`QueueInterface::capabilities(): TaskCapabilities` 声明驱动支持的能力位。
能力错配 fail-fast：不支持的选项取默认值静默通过、非默认值时 put() 抛
`kuiper\task\exception\UnsupportedCapabilityException`；应用可用能力位
写降级逻辑：

```php
use kuiper\task\PutOptions;

// 能力探测降级：投递代码不感知驱动，不支持的能力位退回默认值
$caps = $queue->capabilities();
if ($caps->delay) {
    // 支持 delay 的驱动（file / beanstalkd / db / redis）延迟投放；priority 再探测一层
    $options = new PutOptions(delay: 300, priority: $caps->priority ? 10 : null);
} else {
    $options = null; // 不支持的驱动（swoole）退回默认投递：立即、默认优先级
}
$queue->put($task, $options);
```

**能力矩阵（五后端对照）**：

| 能力 | swoole | file | beanstalkd | db | redis |
|---|---|---|---|---|---|
| `delay` | ✗ | ✓（availableAt 行内标记） | ✓（原生 delayed 状态） | ✓（available_at 字段） | ✓（delayed ZSET + 到期原子搬运） |
| `priority` | ✗ | ✗ | ✓（原生） | ✓（ORDER BY priority 抢占） | ✗（FIFO LIST，按优先级消费代价高，Laravel 亦未支持） |
| `tube` | ✗ | ✗（单文件队列） | ✓（原生 tube） | ✓（tube 列 + 消费端配置） | ✓（按键前缀分队列） |
| `ttr` | ✗ | ✗（批次级回收，不可配置） | ✓（原生 TTR） | ✓（reserved_at + ttr 租约） | ✓（processing ZSET 租约 + 回收） |
| `stat` | ✗ | ✗ | ✓（stats-job） | ✓（表记录天然支持） | ✓（index 定位 + 生命周期计数内嵌 member） |
| `onFinish` | ✓（Swoole 原生） | ✗ | ✗ | ✗ | ✗ |
| `RetryException` 重试 | ✗（记录后丢弃） | ✓（attempts 计数 + 退避） | ✓（releases 原生计数） | ✓（attempts 计数 + 退避） | ✓（attempts 计数 + 退避） |
| 毒任务兜底 | 记录后丢弃 | 失败队列文件（`queue.txt.failed`） | bury | buried 状态（行保留现场） | buried ZSET（payload 原样保留现场） |
| 多实例消费安全 | 不适用 | 建议单实例 | ✓（reserve 原子） | ✓（SKIP LOCKED 抢占） | ✓（Lua 脚本原子抢占 / 搬运 / 回收） |

> 四后端路线已全部交付（file / beanstalkd / db / redis，加上 swoole 进程内
> 通道共五种驱动形态）；接口与能力位集已随 P1 冻结，后续演进仅限驱动
> 内部增强（如把 redis 的 priority 从 ✗ 翻为 ✓ 需引入排序结构，行为
> 增强不改接口）。

## 重试与毒任务兜底

失败重试是**消费框架层的统一机制**（与存储后端无关）：处理器显式抛
`kuiper\task\exception\RetryException`（可带 `delay` 退避秒数与
`maxRetries` 重试上限，默认 60s / 3 次）：

```php
use kuiper\task\exception\RetryException;
use kuiper\task\TaskInterface;

public function process(TaskInterface $task)
{
    try {
        return $this->remoteCall($task);
    } catch (TransientHttpException $e) {   // 应用侧的瞬态异常
        // 稍后重试：30s 退避，最多重试 5 次（超限按毒任务兜底处置）
        throw new RetryException(delay: 30, maxRetries: 5);
    }
}
```

各驱动对 `RetryException` 的映射：

| 驱动 | 重试机制 | 重试上限依据 | 超限处置 |
|---|---|---|---|
| beanstalkd | `release`（退避 delay） | 原生 `releases` 计数（`releases > maxRetries` 才 bury） | bury（需人工 kick） |
| db | 写回 ready（`attempts` +1、按 delay 推进 `available_at`） | 表列 `attempts` 计数（`attempts > maxRetries` 才 buried） | `buried` 状态（行保留现场） |
| redis | 重投 delayed ZSET（`attempts` +1、score 按 delay 推进） | member 内嵌 `attempts` 计数（`attempts > maxRetries` 才入 buried） | buried ZSET（payload 原样保留现场） |
| file | 任务行写回队列（`attempts` +1、按 delay 重新到期） | 行内 `attempts` 计数（`attempts > maxRetries` 才落失败） | 落入失败队列文件 |
| swoole | 无（异常等价普通失败，记录后丢弃） | — | — |

重试上限语义（四驱动统一）：`maxRetries = N` 时任务**总运行 N+2 次**
（额外重试 N+1 次）——beanstalkd 按原生 `releases` 计数、db / redis /
file 按 `attempts` 计数，判定式统一为 `计数 > maxRetries` 才兜底
（与 job-queue 现网的 `releases > maxRetries` 判定一致；db / redis
v0.9.5 起对齐，此前两驱动为 `>=` 判定少跑一次）。

未抛 `RetryException` 的处理失败按**毒任务兜底**处置（不自动重试）：
beanstalkd 端 bury 保留现场；文件驱动落入失败队列文件
`queue.txt.failed`（每行可独立重放——把行拷回 `queue.txt` 即重新投递）；
db 驱动置为 `buried` 状态（payload 原样保留在表中，人工排查后经
`task-cleanup --kick` 重放或按保留策略清理）；redis 驱动写入 buried
ZSET（payload 原样保留，人工排查后经 `kick()` 重放或按保留期清理）；
失败原因见消费进程日志。

### 普通异常的重试策略（beanstalkd 可选）

临时性故障（密钥过期、下游瞬断）场景需要"失败也重试、保证至少运行一次"，
beanstalkd 驱动支持可选的普通异常重试策略（自 job-queue FailStrategy
RETRY 平移，默认关闭保持 bury 现状）：

```bash
export TASK_BEANSTALK_FAIL_STRATEGY=retry          # 默认 bury
export TASK_BEANSTALK_MAX_FAILURE_RETRIES=5        # releases 超过它才 bury（默认 5）
```

开启后普通异常按 beanstalkd 原生 `releases` 计数判定：`releases <= max`
时 `release` 重投（指数退避 `15s × 2ⁿ`，位移封顶 8 次、上限 1 小时），
超过 `max` 后 bury。退避基数与上限未暴露 env（用生产验证过的默认值）。

## 驱动选型（该选哪个）

先按场景选，再看能力位是否够用。`TASK_DRIVER` 显式指定驱动；未指定时
`swoole` 模式且 `SWOOLE_TASK_WORKER_NUM>0` 走 swoole 驱动，其余情况默认
文件驱动。

| 场景 | 推荐驱动 | 理由 |
|------|---------|------|
| 本地开发、CI、无中间件环境 | **file** | 零依赖：只要一个目录（`TASK_QUEUE_PATH`），无需 PDO/中间件；容器里跑完即弃也合适 |
| 生产多实例、要求任务不丢 | **db（MySQL 8）** | 短事务抢占（`FOR UPDATE SKIP LOCKED`）保证同一任务不被两个实例取走；租约回收 + 毒任务 buried 兜底最完整 |
| 已有 beanstalkd 中间件 | **beanstalkd** | 复用现有中间件，支持 SRV 发现与多端点故障转移 |
| 已有 redis、偏低延迟 | **redis** | LIST/ZSET + Lua 脚本保证多实例原子；不支持优先级 |
| swoole 模式原生 task worker | **swoole** | 进程内投递，无需外部中间件；仅在 swoole 模式可用 |

### 能力位对照

能力位为 false 时，对应的非默认选项会在 `put()` 抛错（不是静默忽略），下表
与各驱动的 `capabilities()` 实现一致：

| 驱动 | delay | priority | tube | ttr | stat | onFinish |
|------|-------|----------|------|-----|------|----------|
| file | ✅ | ❌ | ❌ | ❌ | ❌ | ❌ |
| db（MySQL 8） | ✅ | ✅ | ✅ | ✅ | ✅ | ❌ |
| beanstalkd | ✅ | ✅ | ✅ | ✅ | ✅ | ❌ |
| redis | ✅ | ❌ | ✅ | ✅ | ✅ | ❌ |

### 为什么不提供 SQLite 版 db 驱动

db 驱动的并发抢占依赖 `SELECT ... FOR UPDATE SKIP LOCKED`（MySQL 8 / PostgreSQL
语法），SQLite 不支持该语法；要让同一驱动在 SQLite 上工作，得在驱动内部再实现
一套乐观抢占（`UPDATE ... WHERE state='ready'` + 检查影响行数），实现与测试
矩阵都要翻倍。而 SQLite 是单写者整库锁模型，与文件驱动一样不是水平扩展形态，
多进程并发消费会频繁 `SQLITE_BUSY`，并不能解决文件驱动的多实例局限。

结论：**要本地零依赖持久化用 file 驱动；要多实例安全的持久化用 MySQL 版 db
驱动**，不需要 SQLite 中间形态。

### 文件驱动的语义边界

- 抢占用 `rename` 的原子性（整批文件改名为 processing 文件），多消费进程
  并发时同一批只会被一个进程抢到；
- **建议单实例使用**：多实例部署下，若进程在「已 rename 未处理完成」窗口崩溃，
  残留任务由回收路径恢复，恢复窗口内可能重复投递（即至多一次语义）；
  生产多实例请选 db / beanstalkd / redis；
- 残留回收失败（权限/IO 错误）会暂停消费并把 processing 文件 rename 回队列
  文件重试，不会丢任务。

## swoole 驱动

```bash
SWOOLE_TASK_WORKER_NUM=1 SERVER_MODE=swoole php public/index.php
```

task worker 由 `SwooleHttpRunner` 创建，任务在独立进程内消费，容器独立构建。
投递固定由 Swoole 派发 task worker（v0.9 起不再支持指定 workerId——纯
swoole 概念，多后端形态下无统一语义）。server 未运行 / 无可用 task worker
时 `server->task()` 返回 false，投递显式抛 `RuntimeException`（不退化成
taskId `0` 让任务静默丢失）。

## beanstalkd 驱动

`TASK_DRIVER=beanstalkd` 显式启用（独立中间件服务，与 SERVER_MODE 无关，
php / swoole / frankenphp 模式均可投递）：

```bash
composer require pda/pheanstalk   # 驱动依赖（suggest，装了才可启用）

export TASK_DRIVER=beanstalkd
export TASK_BEANSTALK_HOST=beanstalk.infra.svc.cluster.local   # 默认 127.0.0.1
export TASK_BEANSTALK_PORT=11300                               # 默认 11300
export TASK_BEANSTALK_TUBE=default                             # 默认 default

# 消费：task-worker 命令常驻进程（与文件驱动同一命令）
php bin/console task-worker
```

**部署依赖**：

- 需要**独立 beanstalkd 服务**；多副本消费天然安全（reserve 原子抢占），
  可水平扩容 task-worker 实例；
- **k8s 下必须挂载持久卷并以 `-b <目录>` 参数启动 beanstalkd**（开启
  binlog 持久化）——否则 beanstalkd 进程重启丢全部未消费任务；
- put() 到 tube、消费端 watch 对应 tube（`TASK_BEANSTALK_TUBE` 配置默认
  消费队列；`PutOptions(tube: 'xxx')` 投递到指定队列）；tube 隔离：
  消费端只 watch 自己的 tube（新连接默认的 `default` tube 会被显式
  ignore，不串消费）；
- pheanstalk 未安装且未显式选 `beanstalkd` 驱动时零装配（无副作用）；
  显式选择但未安装时装配期抛异常指引 `composer require pda/pheanstalk`。

**运维观察**（消费进程日志）：

- 驱动就绪：`[BeanstalkQueue] task driver beanstalkd ready`（含
  `endpoints` / `tube` / `capabilities` 位，部署后据此确认生效配置）；
- 重试：`retry job ... (release n/max, delay ds)` warning（`release`
  计数可在 `TaskStat` 里查到）；
- 毒任务：`stop retrying job ... buried` / `job ... failed, buried`
  error——bury 的 job 需人工排查后 `kick` 恢复（beanstalkd 原生命令或
  管理工具）。

### 租约（TTR）与长耗时处理器

处理耗时超过 job 的 TTR 时，beanstalkd 把 job 放回 ready（`timeouts` +1），
本连接不再持有 reserved 所有权；若另一消费者已取走它，beanstalkd 对本连接
的 `delete` / `bury` / `release` 一律回 NOT_FOUND。此时驱动：

- 成功路径：记 `lease lost for job ...` warning，埋点 outcome 记
  `lease-lost`，**本次处理结果作废**（at-least-once——任务由其他消费者
  重跑，处理器必须幂等），不再 bury、不冒泡（不会让 task-worker 崩溃）；
- 失败处置路径（bury / release / 重试判定用的 stats-job）：同样降级为仅
  记录，不冒泡。

**建议**：投递方把 `PutOptions::ttr` 设到业务处理耗时的上界之外（null 时
用驱动默认 60 秒）；确需长耗时的处理器可在处理过程中周期性 `touch()` 续租
（pheanstalk 原生命令，驱动当前不代为续租）。

### 多实例下的任务状态查询（stat）

beanstalkd 的 job id 是**每实例独立自增**的数字，跨实例不唯一。多实例
部署下直接拿数字 id 逐实例查 `stats-job`，若正确实例上的任务已消失而
另一实例恰有同 id 的别的任务，会静默查到错误状态。驱动把 put 返回的
`TaskHandle` id 编码为**可路由形态**消除撞号：

```
e{端点hash}:{beanstalkJobId}:{payload摘要}
```

- **端点 hash**：投递成功实例 `host:port` 的 md5 前 12 位十六进制——
  纯函数，同端点配置在任何进程算出同值（跨进程路由一致）；
- **payload 摘要**：投递 payload 字节串的 md5 前 12 位——stat 侧
  `peek` 到 job body 后比对，验证同 id job 的身份。

stat 行为（按 handle id 形态分派）：

| handle id 形态 | stat 行为 |
|---|---|
| 编码 id（本版本 put 返回） | 解析前缀**直达投递实例**，peek 比对摘要验证身份后返回状态。查无此 job（已消费删除）或身份不匹配（实例无 binlog 重启后 id 复用）→ 返回 null 且**不扫描其他实例**——其他实例的同 id 是别人的任务（宁可 null 不可错值） |
| 编码 id，前缀端点已缩容 / 不可达 | 降级扫描其余候选端点，逐个 peek 校验指纹，匹配才返回；全部不匹配返回 null |
| 裸数字 id（旧版本签发的 handle） | 兼容路径：单实例部署保持旧扫描行为（无跨实例撞号风险）；多实例部署下进程内没有该 id 的投递记录（跨进程查询、进程重启后）时无法验证身份，**返回 null**（旧行为此场景就是撞号错值，null 即修复） |

兼容期说明：升级后新 put 一律返回编码 id；存量裸数字 handle 随任务
消费逐渐清零。多实例部署的旧 handle 跨进程 stat 会得到 null（而不是
可能错的状态）——单进程内 stat（同进程 put 后查询）不受影响（投递
记录在进程内存中，仍可校验）。

## beanstalkd 增强（多端点 / SRV / 消费编排池 / 埋点）

以下增强自 job-queue 生产实践平移（beanstalkd 多实例生产形态的硬前置），
全部是驱动构造器扩展与新可选组件——七接口面（QueueInterface / PutOptions /
TaskHandle / TaskCapabilities / ConsumerInterface / QueueStatInterface /
RetryException）零变更，能力位定义不变。

### 多端点故障转移与 SRV 发现（投递端）

端点来源优先级从高到低：

| env | 说明 | 默认 |
|---|---|---|
| `TASK_BEANSTALK_SRV_NAME` | DNS SRV 记录名（k8s headless service），启动期解析端点列表（CoreDNS 尾点处理、按 `TASK_BEANSTALK_PORT` 过滤），解析为空 fail-fast | 未设置 |
| `TASK_BEANSTALK_ENDPOINTS` | 逗号分隔 `host:port` 列表（多端点，`host:port,host:port,...`） | 未设置 |
| `TASK_BEANSTALK_HOST` / `TASK_BEANSTALK_PORT` | 单端点 | `127.0.0.1` / `11300` |

- put 逐候选投递：**连接失败与基础设施类错误**（`ioerror` /
  `out_of_memory`）切换下一候选并进入 **5s 冷却表**；全部候选冷却时
  仍然尝试（熔断不挡投递）；**确定性错误**（`JOB_TOO_BIG` 等）直接抛
  给业务方，不做无谓切换；
- `stat` 按投递时编码进 handle id 的实例路由**直达**查询（多实例下
  job id 是每实例独立编号，逐实例盲查会撞号），实例不可达 / 已缩容时
  降级扫描其余候选并校验 job 身份，全部查无返回 `null`——详见
  [多实例下的任务状态查询](#多实例下的任务状态查询-stat)；
- 消费固定主端点（故障转移是投递端语义；消费端随端点集扩缩由下面的
  消费编排池承接）。

### 消费编排池（task-worker-pool 命令）

单端点 + 少量任务用 `task-worker` 命令即可；**beanstalkd 多实例生产
形态用 `task-worker-pool`**（master + pcntl fork N 个消费 worker）：

```bash
php bin/console task-worker-pool                                        # 启动（阻塞）
php bin/console task-worker-pool --tubes='default=2&important=4'        # 覆盖 TASK_POOL_TUBES
php bin/console task-worker-pool --stop                                 # 向 pidfile 的 master 发 SIGTERM
```

| env | 说明 | 默认 |
|---|---|---|
| `TASK_POOL_TUBES` | tube 并发配置：数字（默认 tube 并发）或 `default=2&important=4`；**必须含默认 tube**（投递端未指定 tube 时落在默认队列，漏配会堆积无人消费） | `1` |
| `TASK_POOL_MAX_JOB_REQUEST` | 单 worker 周期重启阈值（处理满自动退出由 master 拉起，防长生命周期内存泄漏） | `1000` |
| `TASK_POOL_DRAIN_TIMEOUT` | master 停止时等待 worker 优雅退出的上限秒，超时升级 SIGKILL；k8s 下应小于 `terminationGracePeriodSeconds` | `10` |
| `TASK_POOL_HEALTH_FILE` | 健康文件路径（worker 每次消费循环后刷新；未配置禁用健康检查） | 未设置 |
| `TASK_POOL_PID_PATH` | pid 文件目录（`--stop` 需要，按 tube 名命名） | 未设置 |
| `TASK_POOL_ENDPOINT_REFRESH_INTERVAL` | SRV 端点重解析周期秒 | `30` |
| `TASK_POOL_SLEEP_INTERVAL` | 队列空闲轮询间隔秒 | `1` |

端点来源与驱动一致（`TASK_BEANSTALK_ENDPOINTS` 静态列表或
`TASK_BEANSTALK_SRV_NAME` 动态 SRV）。自愈语义（都走"退出让容器重启"
路线，k8s 重建 Pod 后重新解析）：

- **端点自愈**：SRV 模式下 master 每 30s 重解析端点并做槽位 diff——
  停掉消失端点的槽位、为新端点补位；DNS 抖动保护（空解析结果不变更）；
- **短命崩溃**：同一槽位连续 5 次 1 秒内崩溃 → master `exit(1)` 触发
  容器重启，避免 fork 风暴掩盖真实故障；
- **健康检查**：全部 worker 超过 120s 无消费（含启动宽限期）→ master
  `exit(1)`，避免"进程存活但失去消费能力"的静默故障；
- **优雅退出**：SIGTERM 转发全部 worker（处理完当前任务即停），
  drainTimeout 内未退出升级 SIGKILL。

需要 ext-pcntl；仅 `TASK_DRIVER=beanstalkd` 时装配 pool bean（其他
驱动下执行命令会明确报错）。

### 失败生命周期事件

驱动在各处置点经容器事件总线派发通知型事件（监听器异常不影响消费
处置流程；毒 payload 无任务对象不派发）：

| 事件 | 触发点 | 字段 |
|---|---|---|
| `kuiper\task\event\TaskProcessedEvent` | 成功处理（delete / 处理完成） | `task` / `driver` / `taskId` |
| `kuiper\task\event\TaskFailedEvent` | 失败处置落地后 | `task` / `driver` / `taskId` / `throwable` / `disposition` |

`TaskFailedEvent::$disposition` 取值：`retry`（RetryException 或
FailRetry 退避重投）、`buried`（beanstalkd / db / redis 的 bury）、
`failed-file`（文件驱动失败队列文件）。四个消费驱动（beanstalkd /
db / redis / file）统一派发——对照 job-queue 的 `JobFailedEvent`
下游三类依赖（埋点 / 失败上报 / 告警）。

### 任务链路埋点（可选，kuiper/otel）

`kuiper\task\telemetry\TaskTelemetry` 提供投递端 PRODUCER span、消费端
CONSUMER span、`messaging.process.messages` 计数与处理耗时直方图。
**kuiper/otel 是 suggest 可选依赖**——未安装时零装配（驱动内全部调用
零开销），安装且启用 otel 后四个消费驱动（beanstalkd / db / redis /
file）自动生效，无配置项。

跨进程 trace 接续：投递端 put 时把当前 trace context 以 W3C
traceparent 写入 `AbstractTask` 的 `traceContext` 槽位（随 serialize
跨进程携带）；消费端提取后接续同一条 trace。自定义 `TaskInterface`
实现（不继承 `AbstractTask`）无槽位，退化为每任务自起新 trace（与
未启用 otel 行为等同）。

## db 驱动（MySQL 8）

`TASK_DRIVER=db` 显式启用（任务落**应用自有数据库**，与 SERVER_MODE 无关，
php / swoole / frankenphp 模式均可投递）：

```bash
composer require kuiper/db         # 驱动依赖（suggest，装了才可启用）

export TASK_DRIVER=db
export TASK_DB_TABLE=kuiper_task   # 默认 kuiper_task
export TASK_DB_TUBES=default       # 逗号分隔，默认 default

# 消费：task-worker 命令常驻进程（与文件 / beanstalkd 驱动同一命令）
php bin/console task-worker
```

连接复用 kuiper/db 的 `ConnectionInterface` bean（应用经 DbConfiguration
装配、`application.database` 配置连接），task 组件不引入新的连接管理。
kuiper/db 未安装且未显式选 `db` 驱动时零装配（无副作用）；显式选择但
未安装时装配期抛异常指引 `composer require kuiper/db`；容器里没有
`ConnectionInterface` bean（未启用 DbConfiguration）时装配期抛异常提示
配置数据库连接。

**建表 DDL（安装时手工执行，框架不自动建表）**：

```sql
CREATE TABLE kuiper_task (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tube VARCHAR(128) NOT NULL DEFAULT 'default',
    payload BLOB NOT NULL,
    priority INT UNSIGNED NOT NULL DEFAULT 1024,
    state ENUM('ready','reserved','buried') NOT NULL DEFAULT 'ready',
    available_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
    reserved_at BIGINT UNSIGNED NULL DEFAULT NULL,
    ttr INT UNSIGNED NOT NULL DEFAULT 60,
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    reserves INT UNSIGNED NOT NULL DEFAULT 0,
    timeouts INT UNSIGNED NOT NULL DEFAULT 0,
    buries INT UNSIGNED NOT NULL DEFAULT 0,
    kicks INT UNSIGNED NOT NULL DEFAULT 0,
    created_at BIGINT UNSIGNED NOT NULL,
    updated_at BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (id),
    KEY idx_task_poll (tube, state, priority, id),
    KEY idx_task_reclaim (state, reserved_at),
    KEY idx_task_cleanup (state, updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

列语义：`payload` 存 `serialize(TaskInterface)` 强类型 DTO（与 file /
beanstalkd 同源）；`available_at`（unix 秒，`<= now` 可抢占）承载
delay 与重试退避；`reserved_at`（租约起点）+ `ttr`（租约秒数）承载
可见性超时；`state` 生命周期 `ready`（含未到期的 delayed——`stat` 时
按 `available_at` 映射）/ `reserved`（消费中）/ `buried`（毒任务兜底，
处理成功的任务直接 DELETE、无 done 状态）；`attempts` 是 RetryException
重试计数（`TaskStat::releases` 映射），`reserves` / `timeouts` /
`buries` / `kicks` 是生命周期计数（stat 十字段直读）。

**抢占语义（多实例消费安全）**：消费端短事务
`SELECT ... WHERE state='ready' AND available_at<=now AND tube IN (...)
ORDER BY priority, id LIMIT 1 FOR UPDATE SKIP LOCKED` 锁行后 UPDATE 为
reserved 再提交——SKIP LOCKED 让并发消费者跳过对方锁住的行，同一任务
不会被两个实例同时取走（MySQL 8 官方推荐的队列抢占模式），task-worker
实例可水平扩容。空转轮询间隔 `TASK_POLL_INTERVAL`（秒，默认 1），
投递→消费延迟 = 轮询周期（db 驱动的固有代价，换持久化与运维简单）。

**租约回收**：每轮消费开头顺带执行
`UPDATE ... SET state='ready', reserved_at=NULL, timeouts=timeouts+1
WHERE state='reserved' AND reserved_at + ttr <= now`——消费端崩溃留下的
reserved 行到期自动回滚重投，多实例并发回收由 UPDATE 行锁天然串行化。

**清理策略（buried 保留策略）**：buried 任务（毒 payload / 重试超限 /
处理失败）不自动清理，保留现场供排查；由 **task-cleanup 命令**按保留
窗口清理（建议运维侧 cron 周期执行，如每天一次）：

```bash
php bin/console task-cleanup                  # 删除 7 天前的 buried 任务（默认保留 7 天）
php bin/console task-cleanup --buried-days=30 # 自定义保留窗口
php bin/console task-cleanup --dry-run        # 只预览数量，不删除
php bin/console task-cleanup --kick=42        # 把 buried 任务 42 踢回 ready 重投
```

`--kick` 对照 beanstalkd kick：任务回到 ready 重新参与抢占（`attempts`
历史保留、`kicks` 计数 +1）；该命令只在 `TASK_DRIVER=db` 时注册
（其他驱动下容器无此命令）。

**运维观察**（消费进程日志）：

- 驱动就绪：`[DbQueue] task driver db ready`（含 `table` / `tubes` /
  `capabilities` 位，部署后据此确认生效配置）；
- 重试：`retry task ... (attempt n/max, delay ds)` warning；
- 毒任务：`stop retrying task ... buried` / `task ... failed, buried`
  error——buried 行经 `task-cleanup --kick=<id>` 重放或按保留策略清理；
- 建议监控：`SELECT state, COUNT(*) FROM kuiper_task GROUP BY state`
  （`reserved` 长期堆积 = 消费端瓶颈；`buried` 增长 = 处理器持续失败），
  表体量随清理策略收敛（成功即删，表内只有未消费与 buried 行）。

**部署依赖**：MySQL 8（SKIP LOCKED 语法要求 8.0+）；时间比较统一走
应用侧时间源，多实例部署要求节点 NTP 对时（秒级漂移即可，ttr 租约是
60s 级）。连接类异常直接抛出（put 端抛给应用、消费端进程退出由容器
重启接管）。

## redis 驱动

`TASK_DRIVER=redis` 显式启用（任务落 redis 结构，与 SERVER_MODE 无关，
php / swoole / frankenphp 模式均可投递）：

```bash
composer require predis/predis   # 或使用 ext-redis 扩展（二选一，ext-redis 优先）

export TASK_DRIVER=redis
export TASK_REDIS_DSN=redis://:secret@redis.infra.svc.cluster.local:6379/2
# 或分项配置：TASK_REDIS_HOST / TASK_REDIS_PORT / TASK_REDIS_PASSWORD / TASK_REDIS_DATABASE
export TASK_REDIS_PREFIX=kuiper:task:   # 键前缀，默认 kuiper:task:
export TASK_REDIS_TUBES=default         # 逗号分隔，默认 default

# 消费：task-worker 命令常驻进程（与其他驱动同一命令）
php bin/console task-worker
```

**键结构**（按 tube 分前缀，多应用共用一个 redis 实例时以
`TASK_REDIS_PREFIX` 划分键空间）：

```
{prefix}seq               INCR 计数器（任务 id，即 TaskHandle）
{prefix}ready:{tube}      LIST   待消费（LPUSH 投递 / RPOP 消费，FIFO）
{prefix}delayed:{tube}    ZSET   延迟任务（score = 到期时间戳）
{prefix}processing:{tube} ZSET   消费中（score = 租约到期时刻 = reserve 时刻 + ttr）
{prefix}buried:{tube}     ZSET   毒任务（score = 埋葬时刻，保留期清理依据）
{prefix}index             HASH   id → `{tube}\0{member}`（stat 定位与 kick 入口）
```

任务 member（全局唯一、投递后不变）是「7 段生命周期元数据前缀 +
serialize(task) 强类型 DTO」——`{id}:{ttr}:{attempts}:{reserves}:
{timeouts}:{buries}:{kicks}:{payload}`。计数内嵌 member（单一数据源，
无旁路状态），任务移动与 index 更新同在一个 Lua 脚本内完成。

**原子性与多实例安全**（Lua 脚本在 redis 单线程内串行执行，同一脚本
内的多步操作原子）：

- **抢占**：`RPOP ready` → `ZADD processing`（登记租约）→ 更新 index
  在一个脚本内完成，同一任务不会被两个实例同时取走；
- **延迟搬运**（delayed → ready）：`ZRANGEBYSCORE` 只观察候选集，所有权
  判定在 `ZREM`——返回 1 的实例独得该任务，两实例并发搬运同一到期任务
  绝不重复入队（有 fork 双进程并发搬运的专项验证）；
- **租约回收**（processing → ready）：同款 `ZREM` 先到先得，多实例并发
  回收同一超租约任务只回滚一次；
- **处理语义**：任务取走后处理超过 ttr 未确认（消费者崩溃 / 卡死）会被
  回收重投——**at-least-once 语义，处理器需幂等**（与 beanstalkd / db
  驱动的租约语义一致）；
- **租约丢失时的失败处置**：处理期间任务已被回收（processing 里没有这个
  member）时，retry / bury 不再静默丢弃——按任务 id（index）重新定位任务
  当前所在结构并覆盖写回 delayed / buried，`attempts` / `buries` 照常推进
  （与 db 驱动 `requeue()` 无条件 UPDATE 的语义对齐），并记 warning；
  任务已被其他消费者 ack（index 无此 id）时记 error 日志；
- **不支持 Redis Cluster**：Lua 脚本访问多个键（tube 键 + index），
  cluster 下跨 slot 脚本不可用；单实例 / 主从 / 哨兵架构均可部署
  （哨兵主从切换期间短时不可投递，进程重启后恢复）。stat 的 ready
  态定位用 `LPOS`，要求 redis-server ≥ 6.2。

**能力说明**：`priority` 为 ✗——ready 是 FIFO LIST，按优先级消费需
每优先级一个 list 或全量 ZSET 排序，代价高（Laravel 的 redis queue
亦未支持优先级）；put 带 priority 显式抛异常（能力错配 fail-fast），
需要优先级的场景换 beanstalkd / db 驱动。

**连接策略**（对照 kuiper/cache 的 RedisFactory 模式，不依赖 cache 包——
task 的依赖树不引入 swoole）：

1. 显式 `TASK_REDIS_DSN`（支持 `redis://:password@host:port/db` 与
   `rediss://` TLS）或 `TASK_REDIS_HOST` 等分项配置 → 自建连接
   （ext-redis 同步建连快速失败，未装扩展回落 predis 惰性连接）；
2. 未配置时容器已有 `\Redis` bean（kuiper/cache 装配的 redis 连接）→
   复用，task 队列与缓存共享连接（含 otel TracingRedis 埋点连接）；
3. 都没有 → 自建默认 `redis://127.0.0.1:6379`.

ext-redis 与 predis/predis 都是 suggest（二选一即可用）；显式选择
`TASK_DRIVER=redis` 但两者都缺失时装配期抛异常指引安装。

**运维观察**（消费进程日志）：

- 驱动就绪：`[RedisQueue] task driver redis ready`（含 `prefix` /
  `tubes` / `connection`（ext-redis 或 predis 连接类名）/ `capabilities`
  位，部署后据此确认生效配置与键空间）；
- 重试：`retry task ... (attempt n/max, delay ds)` warning；
- 毒任务：`stop retrying task ... buried` / `task ... failed, buried`
  error——buried 任务经 `kuiper\task\redis\RedisQueue::kick(TaskHandle)` 重放或按保留期
  清理；
- 积压监控（redis-cli）：

  ```
  LLEN  {prefix}ready:{tube}        # 待消费积压
  ZCARD {prefix}processing:{tube}   # 消费中（长期堆积 = 消费端瓶颈）
  ZCARD {prefix}delayed:{tube}      # 延迟队列
  ZCARD {prefix}buried:{tube}       # 毒任务（增长 = 处理器持续失败）
  ```

**buried 保留策略**：buried 任务不自动清理，保留现场供排查；保留窗口
内的清理与预览经驱动方法执行（对照 db 驱动的 `task-cleanup` 语义，
建议运维侧脚本 / cron 周期调用，如应用内 console 命令或一次性脚本
`$queue->purgeBuried(7)`；`countBuried(7)` 可预览数量）。

**内存注意**：每个未完成任务在 redis 中占一个 member（约 payload 大小
+ 100 字节级元数据前缀）+ index HASH 一个 field（约同量级）——积压
10 万任务约十几 MB 量级；`{prefix}index` 的 field 在任务消费完成时
原子删除，无泄漏路径（purge 同步删除）；大量积压场景请监控
`MEMORY USAGE {prefix}index` 并扩容或加速消费。

**投递→消费延迟**：= `TASK_POLL_INTERVAL`（默认 1s 轮询）+ 延迟搬运
轮询（delay 秒级精度），redis 驱动的固有轮询代价（换原子性与运维
简单；如需更低延迟可调小 `TASK_POLL_INTERVAL`）。

## 进程文件驱动（task-worker 命令）

php / frankenphp 模式，或 swoole 模式未启用 task worker 时，队列落文件、
由常驻命令消费：

```bash
# 常驻消费（SIGTERM / SIGINT 优雅退出：处理完当前任务再停）
php bin/console task-worker

# 跑一批待处理任务即退出（配合 cron / systemd 检查）
php bin/console task-worker --once
```

> 优雅退出需要 **ext-pcntl**：缺失时 SIGTERM 直接终止进程（正在处理的
> 批次留在 processing 文件，下次启动自动回收重投——不丢任务，但被中断
> 的任务会重复执行一次）。

### 运维观察（task-worker 日志）

- **驱动就绪**：进程启动日志一行 `[FileQueue] task driver file ready`（含
  `queue_path` 与 `capabilities` 位），据此确认队列目录与生效能力；
- **消费节奏**：每轮消费结束记 `consumed N task(s)`（N 为本轮处理数）；
  空闲轮询间隔由 env `TASK_POLL_INTERVAL`（秒，默认 1）控制；
- **重试**：`retry task (attempt n/max, delay ds)` warning 日志；
- **毒任务**：`task ... failed, moved to failed queue` error 日志——到
  `queue.txt.failed` 按行排查，把行拷回 `queue.txt` 即重新投递；
- **积压**：`queue.txt` 行数即待处理任务量（含未到期的延迟任务）。

### 队列文件协议

队列目录默认 `{项目根}/runtime/task-queue`（env `TASK_QUEUE_PATH` 优先，
其次配置键 `application.task.queue_path`），目录下三个文件：

- `queue.txt`：待处理任务，投递侧追加、消费侧 **rename 原子抢占**整批；
- `queue.txt.processing`：已被某消费进程抢占、正在处理的批次；
- `queue.txt.failed`：毒任务兜底的失败队列（每行可独立重放）。

投递与消费共享该目录：HTTP 容器与 task-worker 容器挂同一 storage 卷
（sidecar 部署形态）即可。任务行的物理格式属内部协议，见
[实现细节（维护者）](#task-internals)；运维排查看文件存在性与行数即可
判断积压与残留。

### 消费语义

- **去重**：同批读取的任务串完全相同（`serialize` 后一致）时只处理一次；
- **优雅退出**：SIGTERM / SIGINT 后当前任务处理完即停，批内剩余任务写回
  队列文件（不丢任务；需 ext-pcntl）；
- **崩溃恢复**：批次处理完才删除 processing 文件，进程被 SIGKILL 留下的
  残留在下一轮消费开头回收重投；
- **延迟任务**：`PutOptions(delay)` 记入任务行的 `availableAt`，消费时
  未到期的行写回队列留待下轮（轮询粒度 = `TASK_POLL_INTERVAL`）；
- **重试**：处理器抛 `RetryException` 时任务写回队列（attempts 计数 +
  退避），超限落失败队列文件（见[重试与毒任务兜底](#重试与毒任务兜底)）；
- **消费节奏**：队列空闲时每 `TASK_POLL_INTERVAL` 秒（默认 1）轮询一次。

> 多实例消费时 rename 抢占保证同一批任务不被两个进程同时认领，但崩溃
> 恢复的回收在多实例下可能重复投递——文件驱动建议单 task-worker 实例部署，
> 多实例需求换 beanstalkd 驱动（reserve 原子）或等 DB 驱动。

### 与 swoole 驱动的语义差异

均为跨进程通道能力差异，投递与处理器代码不变（差异全部体现在
`capabilities()` 能力位与消费侧事件上下文）：

| 项 | swoole 驱动 | 文件驱动 |
|---|---|---|
| `put()` 返回值 | TaskHandle（Swoole taskId） | TaskHandle（本进程投递序号） |
| `onFinish` 回传 | 支持（Swoole 原生透传） | 不支持（能力位 false，非默认值即抛） |
| `TaskEvent::getFromWorkerId()` | 来源 HTTP worker | 固定 `0` |
| `TaskEvent::getTaskId()` | Swoole taskId（与 TaskHandle 同源） | 消费序号（与 TaskHandle 无关） |
| 定时调度（`WorkerStartEvent` 挂 Timer） | 支持 | 不可用（无 Swoole 事件循环，`Swoole\Timer` 挂起监听器会阻塞进程） |

## 处理器解析顺序

与 v0.8 一致，三档依次尝试：

1. 装配期扫描 `#[TaskProcessor]` 注册的分发表；
2. 任务类上的 `#[TaskProcessor(name: ...)]` 惰性反射；
3. 约定类名 `{任务类名}Processor`。

## 自定义驱动

`QueueInterface`（投递）、`ConsumerInterface`（消费）与
`QueueStatInterface`（状态查询，可选）是多后端的扩展缝：自定义驱动实现
相应接口，在自己的配置类里覆盖 `QueueInterface` 定义（应用配置类排在
框架自动装配之后，定义自动生效），`task-worker` 命令消费循环零改动复用。
能力位在 `capabilities()` 里诚实声明（不支持的能力位为 false），
`AbstractQueue::assertPutOptions()` 提供能力错配 fail-fast 的公共实现。

## 启动钩子事件（定时调度）

`kuiper\runtime\event` 提供两个进程生命周期事件，swoole 模式下由
SwooleHttpRunner 在每个 worker（含 task worker）启动 / 停止时、文件驱动下
由 task-worker 命令在启动 / 退出时分发（`workerId=0`、`taskWorker=true`）：

| 事件 | swoole 模式 | 文件驱动 |
|---|---|---|
| `WorkerStartEvent` | onWorkerStart、容器构建后 | task-worker 命令启动后 |
| `WorkerStopEvent` | onWorkerStop（正常退出） | task-worker 命令退出前 |

两者均携带 `getWorkerId()` 与 `isTaskWorker()`（swoole task worker 的
workerId 从 `worker_num` 起连续编号）。

v0.8 的定时调度模式（`WorkerStartEvent` 里 tick）框架化后写法（仅 swoole
驱动可用）：

```php
use kuiper\event\EventListenerInterface;
use kuiper\event\attribute\EventListener;
use kuiper\runtime\event\WorkerStartEvent;

#[EventListener]
class StartSyncTimer implements EventListenerInterface
{
    private static bool $started = false;

    public function __invoke(object $event): void
    {
        if ($event instanceof WorkerStartEvent
            && $event->isTaskWorker()   // 只在 task worker 上调度，避免多 worker 重复执行
            && !self::$started) {
            self::$started = true;
            \Swoole\Timer::tick(1000, static function (): void {
                // 周期任务；也可以在这里 queue->put() 派发一次性任务
            });
        }
    }

    public function getSubscribedEvent(): string
    {
        return WorkerStartEvent::class;
    }
}
```

## 进阶语义

- **任务对象跨进程传输**：任务对象经 PHP `serialize` 传输（swoole 驱动走
  task IPC、文件驱动走队列文件、beanstalkd 驱动走 job payload、db 驱动走
  `payload` BLOB 列、redis 驱动走 member 的 payload 段，强类型任务 DTO，
  与 job-queue 的 json 弱类型格式不兼容），保持可序列化（不要
  在任务对象里持有连接等资源句柄），投递与消费进程的代码版本需一致；
  `taskId / fromWorkerId / server` 在消费分发前由框架注入
  （`AbstractTask::getTaskId()` 等在投递侧读取会抛 `LogicException`；
  文件驱动下 `getServer()` 同样不可用）；
- **事件总线可拦截**：任务包装成 `kuiper\task\TaskEvent` 走容器事件分发器
  （swoole 在 onTask 回调、文件 / beanstalkd / db / redis 驱动在消费循环），
  框架内置
  `TaskEventListener` 转发到分发器；应用可再挂 `TaskEvent` 监听器做前置
  拦截（限流、去重），`stopPropagation()` 可阻断；
- **失败不弄死进程**：v0.9 P1 起 `dispatch()` 不再吞噬异常——处理器抛出
  的 `RetryException` 与其他异常向上传播，由驱动消费端统一处置（重试 /
  毒任务兜底）；swoole 驱动消费端捕获记录后丢弃（进程内通道无重试语义）；
  消费端自身的连接类异常（如 beanstalkd 断连）直接抛出，由进程管理器
  （systemd / k8s restartPolicy）接管重启；
- **队列目录安全**：文件队列的任务串为 `serialize` 反序列化，队列目录
  必须与运行用户同权限、不暴露给 HTTP 可写路径。

## 与 v0.8 的差异

调度语义逐句对照下仅装配方式不同：

| 项 | v0.8 | v0.9（本组件） |
|---|---|---|
| 装配 | `Application::run()` 全托管 | 可选组件 + `TASK_DRIVER` / `SWOOLE_TASK_WORKER_NUM` 开关 |
| 投递签名 | `put(task, workerId, onFinish): int` | `put(task, ?PutOptions): TaskHandle`（workerId 移除；delay/priority/tube/ttr 进 PutOptions） |
| 事件命名空间 | `kuiper\swoole\event\WorkerStartEvent` | `kuiper\runtime\event\WorkerStartEvent` |
| server 抽象 | `kuiper\swoole\server\ServerInterface` | Swoole 原生 `\Swoole\Server` |
| `server\workers\*`（fork 自管进程） | 有 | 移除（由 `console task-worker` 常驻命令承接） |

其余（`put` 预检、处理器三档解析、`onFinish` 透传、`TaskEvent` 拦截）与
v0.8 语义一致。

## 实现细节（维护者） {#task-internals}

业务方使用与配置见上文各节；本节记录**跨版本不保证兼容的内部协议**，
仅供维护者与深度排查参考：

- **文件驱动行格式**：每行为 `base64(serialize(StoredTask))`——信封
  `kuiper\task\StoredTask` 携带任务本体与两个驱动私有元数据字段：
  `availableAt`（延迟到期时间戳，承接 `PutOptions::delay` 与
  `RetryException` 退避）与 `attempts`（重试计数，重试上限判断依据）。
  元数据借信封一起 serialize，行协议保持「一行 = 一次解码」；损坏检测
  统一走 unserialize 失败 → 落 `queue.txt.failed`。跨版本行格式不保证
  兼容（组件随框架同版本演进），升级 task 组件前应清空队列目录残留；
- **beanstalkd payload**：纯 `serialize(task)`（无信封）——重试计数与
  延迟分别由 beanstalkd 原生 `releases` 计数与 delayed 状态承接，无需
  自建元数据；毒 payload（unserialize 失败）直接 bury；
- **redis member 格式**：`{id}:{ttr}:{attempts}:{reserves}:{timeouts}:
  {buries}:{kicks}:{serialize(task)}`——7 段生命周期元数据前缀 + 任务
  DTO（计数内嵌 member，任务移动 / index 更新在 Lua 脚本内原子完成，
  无旁路状态；member 全局唯一，`{prefix}index` HASH 维护 id → member
  归属供 stat 定位与 kick）。前缀格式属内部协议，跨版本不保证兼容，
  升级前应清空相关键（或等待队列自然收敛）；
- **rename 抢占**：消费循环每轮把 `queue.txt` 整体 rename 为
  `queue.txt.processing` 原子认领批次（同目录同文件系统内 rename 是
  原子操作），处理完删除；延迟/重试行与优雅退出的剩余行写回
  `queue.txt`，写回失败时保留 processing 文件由下一轮回收（重复优于
  丢失）；
- **装配结构**：四个驱动配置类按 `TaskDrivers::resolve()` 结果互补装配——
  `swoole` → `TaskConfiguration`（同时注册 `SwooleServerExtension`）、
  `file` → `kuiper\task\file\FileTaskConfiguration`、`beanstalkd` →
  `kuiper\task\beanstalk\BeanstalkTaskConfiguration`（pheanstalk 缺失时装配期抛异常）、
  `db` → `kuiper\task\db\DbTaskConfiguration`（kuiper/db 缺失时装配期抛异常）、
  `redis` → `kuiper\task\redis\RedisTaskConfiguration`（ext-redis 与 predis 都缺失时装配期
  抛异常）；其余驱动解析结果下对应配置类返回零定义。各驱动共用同一套
  处理器分发表（装配期扫描 `#[TaskProcessor]` 批量注册）与
  `TaskEventListener` 事件桥接。

## 环境变量

task 组件的全部环境变量集中如下（归属驱动与生效条件见说明列；各项的
深入语义见上文对应驱动节）：

| 环境变量 | 默认值 | 归属 | 生效条件与说明 |
|---|---|---|---|
| `TASK_DRIVER` | 未设置（自动选择） | 全局 | 显式指定 `file` / `swoole` / `beanstalkd` / `db` / `redis`；非法值、`swoole` 搭配非 swoole 模式，均装配期报错（`beanstalkd` / `db` / `redis` 各自搭配缺失的驱动依赖同样装配期报错） |
| `SERVER_MODE` | `php` | runtime 组件 | 驱动选择输入之一：`swoole` 且 `SWOOLE_TASK_WORKER_NUM>0` 时走 swoole 驱动 |
| `SWOOLE_TASK_WORKER_NUM` | `0` | swoole 驱动 | task worker 进程数；`>0` 且 `SERVER_MODE=swoole` 时启用 task 体系，`0` = 不启用 task 体系（task 组件不注册任何容器定义） |
| `TASK_QUEUE_PATH` | `{项目根}/runtime/task-queue` | file 驱动 | 文件驱动队列目录（env 优先于配置键 `application.task.queue_path`） |
| `TASK_POLL_INTERVAL` | `1` | file / beanstalkd / db / redis 驱动 | `task-worker` 命令队列空闲轮询间隔（秒），四驱动共用（见[性能优化](#性能优化)） |
| `TASK_BEANSTALK_HOST` | `127.0.0.1` | beanstalkd 驱动 | beanstalkd 服务地址（SRV / 多端点都未配置时的单端点回退） |
| `TASK_BEANSTALK_PORT` | `11300` | beanstalkd 驱动 | beanstalkd 服务端口（SRV 解析结果也按它过滤） |
| `TASK_BEANSTALK_TUBE` | `default` | beanstalkd 驱动 | 驱动默认 tube（put 期可用 `PutOptions(tube: ...)` 覆盖） |
| `TASK_BEANSTALK_ENDPOINTS` | 未设置 | beanstalkd 驱动（投递端） | 逗号分隔 `host:port` 多端点列表（优先级低于 `TASK_BEANSTALK_SRV_NAME`，见[多端点故障转移](#多端点故障转移与-srv-发现-投递端)） |
| `TASK_BEANSTALK_SRV_NAME` | 未设置 | beanstalkd 驱动（投递端） | DNS SRV 记录名（k8s headless service），启动期解析端点列表，解析为空 fail-fast（优先级最高） |
| `TASK_BEANSTALK_FAIL_STRATEGY` | 未设置（= bury） | beanstalkd 驱动（消费端） | 设 `retry` 开启普通异常重试策略（`FailRetry`），见[普通异常的重试策略](#普通异常的重试策略-beanstalkd-可选) |
| `TASK_BEANSTALK_MAX_FAILURE_RETRIES` | `5` | beanstalkd 驱动（消费端） | `FAIL_STRATEGY=retry` 时原生 `releases` 超过它才 bury |
| `TASK_DB_TABLE` | `kuiper_task` | db 驱动 | db 驱动队列表名（需按「db 驱动」节 DDL 手工建表） |
| `TASK_DB_TUBES` | `default` | db 驱动 | db 驱动消费的 tube 列表（逗号分隔；put 期可用 `PutOptions(tube: ...)` 投递到指定表内 tube） |
| `TASK_REDIS_DSN` | 未设置 | redis 驱动 | redis 连接 DSN（支持 `redis://:password@host:port/db` 与 `rediss://` TLS；设置后覆盖分项配置与容器 `\Redis` bean 复用） |
| `TASK_REDIS_HOST` | `127.0.0.1` | redis 驱动 | redis 服务地址（DSN 未设置时的分项配置；分项也未配置时复用容器 `\Redis` bean，最后回退自建默认连接） |
| `TASK_REDIS_PORT` | `6379` | redis 驱动 | redis 服务端口（分项配置） |
| `TASK_REDIS_PASSWORD` | 未设置 | redis 驱动 | redis 密码（分项配置；ACL 用户名走 DSN 的 `user:password` 形态） |
| `TASK_REDIS_DATABASE` | `0` | redis 驱动 | redis database 序号（分项配置） |
| `TASK_REDIS_PREFIX` | `kuiper:task:` | redis 驱动 | redis 队列键前缀（多应用共用实例时划分键空间） |
| `TASK_REDIS_TUBES` | `default` | redis 驱动 | redis 驱动消费的 tube 列表（逗号分隔；put 期可用 `PutOptions(tube: ...)` 投递到指定键空间 tube） |
| `TASK_POOL_TUBES` | `1` | 消费编排池（beanstalkd） | tube 并发配置：数字（默认 tube 并发）或 `default=2&important=4`；**必须含默认 tube**（漏配会堆积无人消费） |
| `TASK_POOL_MAX_JOB_REQUEST` | `1000` | 消费编排池（beanstalkd） | 单 worker 周期重启阈值（处理满自动退出由 master 拉起，防长生命周期内存泄漏） |
| `TASK_POOL_DRAIN_TIMEOUT` | `10` | 消费编排池（beanstalkd） | master 停止时等待 worker 优雅退出的上限秒，超时升级 SIGKILL；k8s 下应小于 `terminationGracePeriodSeconds` |
| `TASK_POOL_HEALTH_FILE` | 未设置 | 消费编排池（beanstalkd） | 健康文件路径（worker 每次消费循环后刷新；未配置禁用健康检查） |
| `TASK_POOL_PID_PATH` | 未设置 | 消费编排池（beanstalkd） | pid 文件目录（`--stop` 需要，按 tube 名命名） |
| `TASK_POOL_ENDPOINT_REFRESH_INTERVAL` | `30` | 消费编排池（beanstalkd） | SRV 端点重解析周期秒 |
| `TASK_POOL_SLEEP_INTERVAL` | `1` | 消费编排池（beanstalkd） | 队列空闲轮询间隔秒 |
| `SWOOLE_WORKER_NUM` | `4` | runtime 组件 | web worker 进程数（SwooleHttpRunner，与 task 消费无关，列此备查） |
| `SWOOLE_HOST` / `SWOOLE_PORT` | `0.0.0.0` / `8080` | runtime 组件 | 服务器监听地址 |

选择矩阵（未设置 `TASK_DRIVER` 时）：

| SERVER_MODE | SWOOLE_TASK_WORKER_NUM | 驱动 |
|---|---|---|
| `swoole` | `>0` | swoole |
| `swoole` | 未设置 / `0` | file（兜底） |
| `php` / `frankenphp` | 任意 | file |

显式 `TASK_DRIVER=beanstalkd` / `TASK_DRIVER=db` / `TASK_DRIVER=redis`
在任何模式下生效（独立中间件服务 / 应用自有数据库 / redis 实例）。装配
完成后各驱动在 bean 构建时输出一行能力日志（capabilities 位），部署后
可从日志确认生效驱动。

## 性能优化

各驱动的吞吐 / 延迟特征与实际可调项（全部来自组件暴露的真实配置，
没有的维度写明「无暴露调优项」，不做臆测）：

### 消费节奏与投递→消费延迟

- **`TASK_POLL_INTERVAL`**（默认 `1` 秒）：`task-worker` 命令队列空闲时的
  轮询间隔，文件 / beanstalkd / db / redis 四驱动共用。调小可降低投递→
  消费延迟，代价是空转轮询更频繁（每次一轮消费循环）；
- **db / redis 驱动**：投递→消费延迟 = 轮询周期（固有轮询代价，换持久化
  / 原子性与运维简单），对延迟敏感的场景调小 `TASK_POLL_INTERVAL`；
- **beanstalkd 驱动**：消费是阻塞式 `reserve`（内部固定 1 秒超时让出
  控制权，未暴露 env），任务投递后近实时被消费，`TASK_POLL_INTERVAL`
  只影响空转节奏；
- **swoole 驱动**：Swoole task IPC 推送（无轮询），投递即消费，无延迟
  调优项。

### 消费并发（吞吐）

- **`SWOOLE_TASK_WORKER_NUM`**：swoole task worker 进程数，按任务负载
  调大；
- **`TASK_POOL_TUBES`**：消费编排池按 tube fork 的 worker 并发数
  （`default=2&important=4` 可按队列差异化），beanstalkd 多实例形态的
  纵向扩容手段；
- **多实例水平扩容**：beanstalkd（reserve 原子）/ db（SKIP LOCKED）/
  redis（Lua 原子）三驱动多实例消费安全，task-worker 实例可水平扩容；
  file 驱动建议单实例（崩溃恢复的回收在多实例下可能重复投递，见
  [消费语义](#消费语义)）；
- **单驱动消费循环内无并发**：各驱动 `consume()` 在单进程内逐条 reserve
  处理（文件驱动整批认领后逐行处理），进程内吞吐受处理器本身耗时约束，
  提升吞吐靠加进程（上方两条）而非组件内并行参数——组件未暴露进程内
  并行度调优项。

### 批量与内部固定参数（未暴露 env）

以下参数为组件内部固定值，随版本演进可能调整，不做配置化承诺：

- **redis 每轮脚本批量上限 `BATCH_LIMIT = 100`**（`redis/RedisQueue.php`）：
  延迟搬运 / 租约回收 / 清理脚本的单轮循环规模有界，大积压由消费轮询
  分多轮收敛；
- **beanstalkd 普通异常重试退避**：`FailRetry` 15s 起按 2ⁿ 指数递增、
  位移封顶 8 次、上限 1 小时（生产验证过的默认值，见
  [普通异常的重试策略](#普通异常的重试策略-beanstalkd-可选)）；
- **redis 连接超时**：固定 2 秒（快速失败，未暴露 env）；
- **消费编排池自愈阈值**：健康检查 120s 无消费、同一槽位连续 5 次 1 秒内
  崩溃（触发 master `exit(1)` 让容器重启），见[消费编排池](#消费编排池-task-worker-pool-命令)。

### 内存与积压

- **redis 驱动**：每个未完成任务约占 payload 大小 + 100 字节级元数据
  （member + index HASH field），积压 10 万任务约十几 MB 量级；监控
  `MEMORY USAGE {prefix}index` 与各键长度（见[redis 驱动](#redis-驱动)）；
- **db 驱动**：成功任务即删，表内只有未消费与 buried 行，表体量随
  `task-cleanup` 保留策略收敛（建议 cron 周期执行）；
- **长生命周期内存**：`task-worker-pool` 的 worker 处理满
  `TASK_POOL_MAX_JOB_REQUEST`（默认 1000）自动退出由 master 拉起，防
  PHP 长进程内存泄漏；单进程 `task-worker` 无此机制，长跑场景建议配合
  systemd / k8s 周期重启或换 pool 形态。

## 版本要求

| 依赖 | 版本 / 条件 | 说明 |
|---|---|---|
| PHP | `^8.2` | composer.json `require` 硬约束 |
| 基础组件 | `kuiper/di` `kuiper/event` `kuiper/helper` `kuiper/logger` `kuiper/runtime` `^0.9.4`、`psr/container` `^2.0`、`psr/event-dispatcher` `^1.0`、`psr/log` `^3.0`、`symfony/console` `^6.4 \|\| ^7.4` | 随 `composer require kuiper/task` 自动带入 |
| ext-swoole | swoole 驱动需要 | `SERVER_MODE=swoole` 且 `SWOOLE_TASK_WORKER_NUM>0` 时启用（suggest 声明，装了才可用该驱动） |
| ext-pcntl | `task-worker` 优雅退出、`task-worker-pool` 需要 | 缺失时 SIGTERM 直接终止进程（正在处理的批次留在 processing 文件，下次启动自动回收重投） |
| pda/pheanstalk | `^5.0`，beanstalkd 驱动需要 | suggest 声明；显式 `TASK_DRIVER=beanstalkd` 但未安装时装配期抛异常 |
| kuiper/db | db 驱动需要 | suggest 声明；连接复用应用经 DbConfiguration 装配的 `ConnectionInterface` bean |
| MySQL 8 | db 驱动的存储要求 | 抢占用 `FOR UPDATE SKIP LOCKED`（8.0+ 语法）；多实例部署要求节点 NTP 对时（秒级漂移即可） |
| ext-redis 或 predis/predis | redis 驱动二选一（`^2.0`，ext-redis 优先） | suggest 声明；显式 `TASK_DRIVER=redis` 但两者都缺失时装配期抛异常 |
| redis-server | ≥ 6.2 | redis 驱动 `stat` 的 ready 态定位用 `LPOS`（6.2+ 命令）；不支持 Redis Cluster（Lua 脚本跨 slot 不可用） |
| kuiper/otel | 可选 | 任务链路埋点（suggest，未安装时零装配） |

## 下一步

建议按以下路径继续：

1. 从 v0.8 迁移：阅读 [v0.9 迁移说明](/guide/migration-v0.9)的
   「后台与定时任务」节，按部署形态对号入座选驱动；
2. swoole 驱动部署形态：了解服务器配置与协程环境，见
   [Swoole 模块](/modules/swoole/)；
3. db 驱动的数据库连接配置：`application.database` 与连接池，见
   [数据库模块](/modules/db/)；
4. 进程生命周期事件（预热 / 清理钩子）：`WorkerStartEvent` /
   `WorkerStopEvent` 的分发时机，见
   [运行时模块的应用生命周期](/modules/runtime/lifecycle)；
5. 任务链路埋点（trace 跨进程接续与 messaging 指标）：见
   [可观测性模块](/modules/otel/)；
6. 命令行装配（`task-worker` / `task-worker-pool` / `task-cleanup` 的
   注册机制）：见[命令行模块](/modules/console/)。
