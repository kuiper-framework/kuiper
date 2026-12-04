# Task（后台任务）

`swoole task worker` 驱动的后台任务组件：任务对象经 Swoole task 队列投递到
独立 task worker 进程执行，与 HTTP worker 隔离——慢任务不再阻塞请求。

组件从 v0.8 的 `kuiper\swoole\task\*` 体系恢复，调度语义与 v0.8 一致，
装配方式改为 v0.9 的可选组件模式。

## 安装

```bash
composer require kuiper/task
```

自动带入 `kuiper/runtime`（服务器扩展点接口）与 `kuiper/di`、`kuiper/event`。
swoole task worker 驱动需要 **ext-swoole**（未安装扩展时组件整体不装配）。

## 快速开始

### 1. 启用 task worker

```bash
# task worker 进程数，默认 0（不启用，组件零介入）
SWOOLE_TASK_WORKER_NUM=1 SERVER_MODE=swoole php public/index.php
```

`SWOOLE_TASK_WORKER_NUM` 未设置或为 0 时，`TaskConfiguration` 不注册任何
容器定义，应用行为与未安装本组件完全一致。

### 2. 定义任务与处理器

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

处理器实现 `kuiper\task\ProcessorInterface`，在 task worker 进程内执行：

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

### 3. 投递任务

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
（-1 由 Swoole 派发）；`onFinish` 在任务结果回传时于来源 worker 触发，
签名为 `function (\Swoole\Server $server, int $taskId, mixed $result)`。

## 处理器解析顺序

与 v0.8 一致，三档依次尝试：

1. 装配期扫描 `#[TaskProcessor]` 注册的分发表；
2. 任务类上的 `#[TaskProcessor(name: ...)]` 惰性反射；
3. 约定类名 `{任务类名}Processor`。

## 配置

| 环境变量 | 默认值 | 说明 |
|---|---|---|
| `SWOOLE_TASK_WORKER_NUM` | `0` | task worker 进程数；0 表示不启用 task 体系 |
| `SWOOLE_WORKER_NUM` | `4` | web worker 进程数（runtime 的 SwooleHttpRunner） |
| `SWOOLE_HOST` / `SWOOLE_PORT` | `0.0.0.0` / `8080` | 服务器监听地址 |

> `SWOOLE_TASK_WORKER_NUM` 需配合 `SERVER_MODE=swoole` 使用：
> task worker 由 SwooleHttpRunner 创建，php / frankenphp 模式下无 task 体系
> （这两个模式的进程驱动支持在 roadmap 中）。

## 启动钩子事件（定时调度）

`kuiper\runtime\event` 新增两个进程生命周期事件，由 SwooleHttpRunner 在
每个 worker（含 task worker）启动 / 停止时经容器事件分发器分发：

| 事件 | 时机 | 场景 |
|---|---|---|
| `WorkerStartEvent` | onWorkerStart、容器构建后 | 挂 `Swoole\Timer::tick` 常驻调度 |
| `WorkerStopEvent` | onWorkerStop（正常退出） | 清理 Timer、flush telemetry |

两者均携带 `getWorkerId()` 与 `isTaskWorker()`（task worker 的 workerId
从 `worker_num` 起连续编号）。

v0.8 的定时调度模式（`WorkerStartEvent` 里 tick）框架化后写法：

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

- **任务对象跨进程传输**：任务对象经 Swoole task IPC 序列化（PHP `serialize`），
  保持可序列化（不要在任务对象里持有连接等资源句柄）；
  `taskId / fromWorkerId / server` 在 task worker 分发前由框架注入
  （`AbstractTask::getTaskId()` 等在投递侧读取会抛 `LogicException`）；
- **事件总线可拦截**：`onTask` 把任务包装成 `kuiper\task\TaskEvent` 走容器
  事件分发器，框架内置 `TaskEventListener` 转发到分发器；应用可再挂
  `TaskEvent` 监听器做前置拦截（限流、去重），`stopPropagation()` 可阻断；
- **处理异常不弄死进程**：处理器抛出的异常被记录日志后继续消费后续任务
  （v0.9 起 catch `Throwable`，v0.8 只捕 `Exception`，`Error` 也会被兜住）。

## 与 v0.8 的差异

调度语义逐句对照下仅装配方式不同：

| 项 | v0.8 | v0.9（本组件） |
|---|---|---|
| 装配 | `Application::run()` 全托管 | 可选组件 + `SWOOLE_TASK_WORKER_NUM` 开关 |
| 事件命名空间 | `kuiper\swoole\event\WorkerStartEvent` | `kuiper\runtime\event\WorkerStartEvent` |
| server 抽象 | `kuiper\swoole\server\ServerInterface` | Swoole 原生 `\Swoole\Server` |
| `server\workers\*`（fork 自管进程） | 有 | 移除（进程驱动在 roadmap 中，见迁移指南） |

其余（`put` 预检、处理器三档解析、`onFinish` 透传、`TaskEvent` 拦截）与
v0.8 语义一致。
