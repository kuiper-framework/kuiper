# 应用生命周期

## 概述

runtime 为每次 HTTP 请求维护统一的生命周期事件，三种 runner（php / swoole / frankenphp）语义一致：

- 请求开始分发 `kuiper\runtime\event\RequestStarted`
- 请求结束（无论成功还是抛异常）分发 `kuiper\runtime\event\RequestFinished`，它实现了 `kuiper\event\TelemetryFlushable` 标记接口，是 telemetry 冲刷的边界

> 兼容说明：`kuiper\runtime\event\TelemetryFlushable` 是旧命名空间下的同义接口（已 `@deprecated`，继承自 `kuiper\event\TelemetryFlushable`）。IDE 里可能同时看到两个类，新代码统一用 `kuiper\event\TelemetryFlushable`。

事件分发失败**不影响业务响应**，只写 error_log（分发辅助逻辑在 `RequestLifecycleTrait`，三种 runner 共用）。

## 事件定义

### RequestStarted

```php
<?php

declare(strict_types=1);

namespace kuiper\runtime\event;

final class RequestStarted
{
    public function getRequest(): ServerRequestInterface;

    /** 运行模式：php / swoole / frankenphp */
    public function getRuntime(): string;
}
```

### RequestFinished

```php
<?php

declare(strict_types=1);

namespace kuiper\runtime\event;

final class RequestFinished implements \kuiper\event\TelemetryFlushable
{
    public function getRequest(): ServerRequestInterface;

    /** 响应；抛出异常时为 null */
    public function getResponse(): ?ResponseInterface;

    /** 处理过程中的异常；正常完成时为 null */
    public function getException(): ?\Throwable;

    /** 处理耗时（秒，hrtime 计算） */
    public function getDuration(): float;

    /** 运行模式：php / swoole / frankenphp */
    public function getRuntime(): string;
}
```

### 订阅生命周期事件

监听器写法见[事件模块](/modules/event/)。典型用途：请求级日志、telemetry 冲刷（[otel 模块](/modules/otel/)的 `FlushTelemetryOnRequest` 按 `TelemetryFlushable` 接口订阅 `RequestFinished`）、耗时统计：

```php
<?php

declare(strict_types=1);

namespace App\Listener;

use kuiper\event\attribute\EventListener;
use kuiper\event\EventListenerInterface;
use kuiper\runtime\event\RequestFinished;
use kuiper\runtime\event\RequestStarted;

#[EventListener]
class RequestMetrics implements EventListenerInterface
{
    public function __invoke(object $event): void
    {
        if ($event instanceof RequestFinished && null !== $event->getException()) {
            // 失败请求的特殊处理
        }
    }

    public function getSubscribedEvent(): string
    {
        return RequestFinished::class;
    }
}
```

`RequestStarted` 与 `RequestFinished` 是 final 类，直接用类名作为事件名（精确类名匹配，见[事件模块](/modules/event/)）。

## 三种 Runner

### Psr15Runner（php 模式）

适用 php -S、php-fpm、FrankenPHP classic 模式。每个请求：

1. 用容器里的 PSR-17 工厂构造 `ServerRequestCreator`，`fromGlobals()` 构建请求
2. 分发 `RequestStarted`（runtime 字段为 `php`）
3. `handler->handle($request)` 处理请求
4. 分发 `RequestFinished`（带响应、耗时；异常路径带异常、响应为 null）
5. 正常路径 `emitResponse()` 输出响应（状态码 + 逐个 header + body）；**异常路径把异常 re-throw**（交给 PHP SAPI / Symfony Runtime 处理），不输出响应

容器里没有 PSR-17 工厂（`ServerRequestFactoryInterface` 等）时报 `PSR-17 factories are not available`。

### SwooleHttpRunner（swoole 模式）

Swoole HTTP 服务器。要点：

- handler、请求构造器、事件分发器在 **`onWorkerStart` 回调内**由 `applicationFactory` 重建（每个 worker 一个容器），避免 fork 复制主进程连接；匿名类应用无法按类名重建时才使用 fork 副本
- 每个 `request` 事件：非协程模式下备份 PHP 超全局变量并填充 `$_SERVER` / `$_GET` / `$_POST` / `$_FILES` / `$_COOKIE`（**协程模式不填充**——多个请求交错执行，改写超全局变量会互相污染），构造 PSR-7 请求后走统一的生命周期
- 响应写出按 PSR-7 响应逐段执行（`status()` / `header()` / `end()`）
- **异常路径与 php 模式不同**：分发 `RequestFinished`（响应为 null）后，记 error_log 并直接输出 `500 Internal Server Error`，异常不再向外抛
- **进程级生命周期事件**：每个 worker（含 task worker，`SWOOLE_TASK_WORKER_NUM>0` 时由
  [kuiper/task](/modules/task/) 创建）在 `onWorkerStart`（容器构建后）分发
  `kuiper\runtime\event\WorkerStartEvent`，在 `onWorkerStop` 分发
  `WorkerStopEvent`；两者携带 `getWorkerId()` 与 `isTaskWorker()`。定时
  调度（`Swoole\Timer::tick`）应挂在 `WorkerStartEvent` 上且仅在
  task worker 启动，避免多 worker 重复执行
- 服务器扩展点 `kuiper\runtime\SwooleServerExtension`：组件可通过容器
  注册该接口的 bean 给 server 增加能力（task worker 即经此接入），
  runtime 不硬依赖任何扩展组件
- 配置项见[配置指南](configuration)的 SWOOLE_* 表

### FrankenPhpWorkerRunner（frankenphp 模式）

FrankenPHP worker 模式。在 `frankenphp_handle_request()` 循环里处理请求，每个请求同样走 `RequestStarted` / `RequestFinished` 生命周期；处理 `FRANKENPHP_LOOP_MAX` 个请求后 worker 退出，由 FrankenPHP 重新拉起。响应输出复用 `RequestLifecycleTrait::emitResponse()`（与 php 模式同一份 emit 实现，避免两份逻辑漂移）。

## 生命周期时序

```mermaid
sequenceDiagram
    participant C as 客户端
    participant R as Runner<br/>(Psr15/Swoole/FrankenPhp)
    participant D as 事件分发器
    participant H as 应用 Handler

    C->>R: HTTP 请求
    R->>R: 构造 PSR-7 ServerRequest
    R->>D: dispatch(RequestStarted)
    R->>H: handle($request)
    alt 处理成功
        H-->>R: PSR-7 Response
        R->>D: dispatch(RequestFinished<br/>response, duration)
        R->>C: 输出响应
    else 处理抛异常
        H-->>R: Throwable
        R->>D: dispatch(RequestFinished<br/>exception, response=null)
        R->>C: php 模式 re-throw；swoole 模式输出 500
    end
    Note over D: RequestFinished 实现<br/>TelemetryFlushable，otel 在此冲刷
```

## 与 Telemetry 的集成边界

`TelemetryFlushable` 放在 event 包（而非 otel）是为了避免反向依赖：事件侧实现它、消费侧订阅它。HTTP 请求的边界是 `RequestFinished`；消息队列消费者等其他形态的处理单元，可以让自己的「处理完成」事件实现该接口加入同一套冲刷机制，无需修改冲刷监听器（见[事件模块](/modules/event/)）。

注意事件分发器与 handler 必须来自同一个容器（Swoole worker 场景由 runtime 保证）——容器里的 Telemetry 是单例，跨容器分发会 flush 到空的 Provider 上。

## 相关页面

- [配置指南](configuration) - SERVER_MODE 与 SWOOLE_* 配置
- [事件模块](/modules/event/) - 监听器写法
- [Web 框架模块](/modules/web/) - handler 层的中间件与路由
