# Task（后台任务）

后台任务组件：任务对象经队列投递到独立进程执行，与 HTTP worker 隔离——
慢任务不再阻塞请求。同一套任务 API（`QueueInterface` / `ProcessorInterface` /
`#[TaskProcessor]`）配两种队列驱动，按环境自动选择：

| 驱动 | 消费进程 | 生效条件 |
|---|---|---|
| swoole task 队列 | Swoole task worker 进程 | `SERVER_MODE=swoole` 且 `SWOOLE_TASK_WORKER_NUM>0` |
| 进程文件队列（默认） | `console task-worker` 常驻命令 | 其余一切（php / frankenphp 模式、或 swoole 未启用 task worker） |

env `TASK_DRIVER=file|swoole` 可显式指定（非法值、以及 `swoole` 搭配非 swoole
模式会在装配期直接报错）。

组件从 v0.8 的 `kuiper\swoole\task\*` 体系恢复，调度语义与 v0.8 一致，
装配方式改为 v0.9 的可选组件模式。

## 安装

```bash
composer require kuiper/task
```

自动带入 `kuiper/runtime`（服务器扩展点接口）与 `kuiper/di`、`kuiper/event`。
swoole task worker 驱动需要 **ext-swoole**；进程文件驱动无扩展要求
（`task-worker` 命令的优雅退出需要 **ext-pcntl**）。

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
use kuiper\task\QueueInterface;

class MailController extends AbstractController
{
    public function __construct(private readonly QueueInterface $queue)
    {
    }

    public function send(): ResponseInterface
    {
        $taskId = $this->queue->put(new SendMailTask('a@example.com', 'hi'));
        // put() 时预检处理器：找不到立即抛 TaskProcessorNotFoundException，
        // 任务不会进队列后静默丢弃
    }
}
```

`put(task, workerId = -1, onFinish = null)`：`workerId` 指定 task worker
（-1 由 Swoole 派发，文件驱动下忽略）；`onFinish` 仅 swoole 驱动支持
（结果回传来源 worker 时触发），文件驱动传入即抛
`InvalidArgumentException`。

投递代码**不感知驱动**：swoole 模式下经 `server->task()` 直投 task worker；
php / frankenphp 模式下写入队列文件立即返回，由 `task-worker` 命令异步消费。

## swoole 驱动

```bash
SWOOLE_TASK_WORKER_NUM=1 SERVER_MODE=swoole php public/index.php
```

task worker 由 `SwooleHttpRunner` 创建，任务在独立进程内消费，容器独立构建。

## 进程文件驱动（task-worker 命令）

php / frankenphp 模式，或 swoole 模式未启用 task worker 时，队列落文件、
由常驻命令消费：

```bash
# 常驻消费（SIGTERM / SIGINT 优雅退出：处理完当前任务再停）
php bin/console task-worker

# 跑一批待处理任务即退出（配合 cron / systemd 检查）
php bin/console task-worker --once
```

### 队列文件协议

队列目录默认 `{项目根}/runtime/task-queue`（env `TASK_QUEUE_PATH` 或配置键
`application.task.queue_path` 覆盖），目录下两个文件：

- `queue.txt`：待处理任务，投递侧追加（每行一个任务对象）、消费侧
  **rename 原子抢占**整批；
- `queue.txt.processing`：已被某消费进程抢占、正在处理的批次。

投递与消费共享该目录：HTTP 容器与 task-worker 容器挂同一 storage 卷
（sidecar 部署形态）即可。

### 消费语义

- **去重**：同批读取的任务串完全相同（`serialize` 后一致）时只处理一次；
- **优雅退出**：SIGTERM / SIGINT 后当前任务处理完即停，批内剩余任务写回
  队列文件（不丢任务；需 ext-pcntl）；
- **崩溃恢复**：批次处理完才删除 processing 文件，进程被 SIGKILL 留下的
  残留在下一轮消费开头回收重投；
- **处理异常不重试**：与 swoole 驱动一致，处理器抛出的异常记录日志后
  丢弃，批次继续；
- **消费节奏**：队列空闲时每 `TASK_POLL_INTERVAL` 秒（默认 1）轮询一次。

> 多实例消费时 rename 抢占保证同一批任务不被两个进程同时认领，但崩溃
> 恢复的回收在多实例下可能重复投递——文件驱动建议单 task-worker 实例部署，
> 吞吐不足时换 DB 队列驱动（见「自定义驱动」）。

### 与 swoole 驱动的语义差异

均为跨进程通道能力差异，投递与处理器代码不变：

| 项 | swoole 驱动 | 文件驱动 |
|---|---|---|
| `put()` 返回值 | Swoole 分配的 taskId | 本进程投递序号 |
| `onFinish` 回传 | 支持（Swoole 原生透传） | 不支持（传入即抛） |
| `TaskEvent::getFromWorkerId()` | 来源 HTTP worker | 固定 `0` |
| `TaskEvent::getTaskId()` | Swoole taskId（与 put 返回值一致） | 消费序号（与 put 返回值无关） |
| 定时调度（`WorkerStartEvent` 挂 Timer） | 支持 | 不可用（无 Swoole 事件循环，`Swoole\Timer` 挂起监听器会阻塞进程） |

## 处理器解析顺序

与 v0.8 一致，三档依次尝试：

1. 装配期扫描 `#[TaskProcessor]` 注册的分发表；
2. 任务类上的 `#[TaskProcessor(name: ...)]` 惰性反射；
3. 约定类名 `{任务类名}Processor`。

## 驱动选择配置

| 环境变量 | 默认值 | 说明 |
|---|---|---|
| `TASK_DRIVER` | 未设置（自动选择） | 显式指定 `file` / `swoole`；`swoole` 要求 `SERVER_MODE=swoole`，否则装配期报错 |
| `SWOOLE_TASK_WORKER_NUM` | `0` | task worker 进程数（swoole 驱动） |
| `SWOOLE_WORKER_NUM` | `4` | web worker 进程数（runtime 的 SwooleHttpRunner） |
| `SWOOLE_HOST` / `SWOOLE_PORT` | `0.0.0.0` / `8080` | 服务器监听地址 |
| `TASK_QUEUE_PATH` | `{项目根}/runtime/task-queue` | 文件驱动队列目录 |
| `TASK_POLL_INTERVAL` | `1` | 文件驱动轮询间隔（秒） |

选择矩阵（未设置 `TASK_DRIVER` 时）：

| SERVER_MODE | SWOOLE_TASK_WORKER_NUM | 驱动 |
|---|---|---|
| `swoole` | `>0` | swoole |
| `swoole` | 未设置 / `0` | file（兜底） |
| `php` / `frankenphp` | 任意 | file |

## 自定义驱动

`QueueInterface`（投递）与 `ConsumerInterface`（消费）是多后端的扩展缝：
自定义驱动（如 DB 队列）同时实现两个接口，在自己的配置类里覆盖
`QueueInterface` 定义（应用配置类排在框架自动装配之后，定义自动生效），
`task-worker` 命令消费循环零改动复用。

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

- **任务对象跨进程传输**：任务对象经序列化传输（swoole 驱动走 task IPC、
  文件驱动走队列文件，均为 PHP `serialize`），保持可序列化（不要在任务
  对象里持有连接等资源句柄），投递与消费进程的代码版本需一致；
  `taskId / fromWorkerId / server` 在消费分发前由框架注入
  （`AbstractTask::getTaskId()` 等在投递侧读取会抛 `LogicException`；
  文件驱动下 `getServer()` 同样不可用）；
- **事件总线可拦截**：任务包装成 `kuiper\task\TaskEvent` 走容器事件分发器
  （swoole 在 onTask 回调、文件驱动在消费循环），框架内置 `TaskEventListener`
  转发到分发器；应用可再挂 `TaskEvent` 监听器做前置拦截（限流、去重），
  `stopPropagation()` 可阻断；
- **处理异常不弄死进程**：处理器抛出的异常被记录日志后继续消费后续任务
  （v0.9 起 catch `Throwable`，v0.8 只捕 `Exception`，`Error` 也会被兜住）；
- **队列目录安全**：文件队列的任务串为 `serialize` 反序列化，队列目录
  必须与运行用户同权限、不暴露给 HTTP 可写路径。

## 与 v0.8 的差异

调度语义逐句对照下仅装配方式不同：

| 项 | v0.8 | v0.9（本组件） |
|---|---|---|
| 装配 | `Application::run()` 全托管 | 可选组件 + `TASK_DRIVER` / `SWOOLE_TASK_WORKER_NUM` 开关 |
| 事件命名空间 | `kuiper\swoole\event\WorkerStartEvent` | `kuiper\runtime\event\WorkerStartEvent` |
| server 抽象 | `kuiper\swoole\server\ServerInterface` | Swoole 原生 `\Swoole\Server` |
| `server\workers\*`（fork 自管进程） | 有 | 移除（由 `console task-worker` 常驻命令承接） |

其余（`put` 预检、处理器三档解析、`onFinish` 透传、`TaskEvent` 拦截）与
v0.8 语义一致。
