# 可观测性模块（OpenTelemetry）

## 概述

Kuiper 的可观测性模块基于 [OpenTelemetry PHP SDK](https://opentelemetry.io/docs/languages/php/)，
为应用提供**分布式追踪（trace）**与**指标（metrics）**采集能力，通过 OTLP/HTTP(protobuf)
把数据推送到 OpenTelemetry Collector。

- **信号开关解耦**：总开关 `OTEL_ENABLED` 控制 trace + metrics 采集与全部埋点；
  logs 信号（`OTEL_LOGS_ENABLED`）独立开关——只导出日志时不必开总开关，
  开组合矩阵见[配置指南](/modules/otel/configuration.md#信号开关组合)。
- **零开销开关**：总开关与 logs 信号都关闭（默认）时所有 Bean 不注册、埋点入口短路，
  不产生任何运行时开销。
- **不依赖 ext-grpc**：OTLP 走 HTTP/protobuf（PSR-18 客户端自动发现 Guzzle）。

```mermaid
flowchart LR
    App[kuiper 应用]

    subgraph Instrumentation[埋点]
        HTTP_IN[TraceWebRequest<br/>SERVER span + http.server.*]
        DB[TraceDbQuery<br/>CLIENT span + db.client.*]
        REDIS[TracingRedis<br/>CLIENT span + db.client.*]
        HTTP_OUT[TraceGuzzleRequest<br/>CLIENT span + http.client.*]
        RPC[TraceRpcClient<br/>CLIENT span]
    end

    COL[OTel Collector<br/>:4318 OTLP/HTTP]
    VM[(VictoriaMetrics<br/>:8428)]
    VT[(VictoriaTraces<br/>:9428)]

    App --> Instrumentation
    Instrumentation -->|OTLP/HTTP protobuf| COL
    COL -->|prometheus remote write| VM
    COL -->|OTLP HTTP| VT
```

## 架构

| 组件 | 说明 |
|------|------|
| `kuiper\otel\Telemetry` | 运行时持有者/门面：构建 TracerProvider、MeterProvider，提供 `tracer()`/`meter()`/`shutdown()`；以容器 Bean + 静态实例两种方式暴露 |
| `kuiper\otel\TelemetryOptions` | 不可变配置值对象，构造时完成全部校验，非法配置抛可读异常 |
| `kuiper\otel\OtelConfiguration` | 配置类：读取环境变量合并到 `application.otel`，按需挂载埋点 |
| `kuiper\otel\ProviderFactory` | Provider 构建器（Resource、采样器、批处理导出） |
| `kuiper\otel\OtlpExporterFactory` | OTLP/HTTP(protobuf) 导出通道 |
| `kuiper\otel\MetricScheduler` | 指标周期导出调度（惰性节流 + 进程结束时兜底导出） |
| `kuiper\otel\TelemetryMetrics` | 指标集合（HTTP/DB/Redis），指标名遵循 OTel 语义约定 |

## 埋点覆盖

| 场景 | 实现 | 语义 | 挂载方式 |
|------|------|------|---------|
| HTTP 入站 | `middleware\TraceWebRequest`（PSR-15） | SERVER span，提取 `traceparent` | `application.web.middleware`（自动插到最前） |
| HTTP 出站 | `middleware\TraceGuzzleRequest`（Guzzle 中间件） | CLIENT span，注入 `traceparent` | `application.http_client.default.middleware`（自动追加） |
| 数据库 | `kuiper\db\otel\TraceDbQuery`（监听 `StatementQueriedEvent`） | CLIENT span | `application.listeners`（由 `kuiper/db` 自动追加） |
| Redis | `redis\TracingRedis`（`\Redis` 子类，经 `RedisFactory` 的 `class` 选项替换连接） | CLIENT span（含命令名） | `\Redis` Bean 自动替换 |
| RPC 客户端 | `kuiper\rpc\otel\TraceRpcClient` | CLIENT span（rpc.* 属性），注入 traceparent | `application.rpc.default.middlewares`（由 `kuiper/rpc` 自动追加） |
| RPC 服务端 | `kuiper\rpc\otel\TraceRpcServer` | SERVER span（rpc.* 属性），提取 traceparent | `application.rpc.server.middleware`（由 `kuiper/rpc` 自动插到最前） |

trace 上下文按 **W3C Trace Context** 规范传播（`traceparent` 请求头），
HTTP 入站提取、HTTP/RPC 出站注入，跨服务 span 归属同一条 trace。

::: tip 从 v0.8 升级？
v0.8 的独立包 `kuiper/metrics` 与 `kuiper/tracing-client` 已由本模块取代，
配置映射与代码对照见[从 v0.8 迁移](/modules/otel/migration-from-v0.8)。
:::

## 快速开始

### 1. 注册配置类

在应用 `src/container.php` 的 `configuration` 数组中加入 `OtelConfiguration`
（其余相关配置类按需）：

```php
<?php

declare(strict_types=1);

return [
    'component_scan' => [
        'App\\attributes',
    ],
    'configuration' => [
        kuiper\logger\LoggerConfiguration::class,
        kuiper\event\EventConfiguration::class,
        kuiper\db\DbConfiguration::class,
        kuiper\cache\CacheConfiguration::class,
        kuiper\http\client\HttpClientConfiguration::class,
        kuiper\otel\OtelConfiguration::class,
        kuiper\web\WebConfiguration::class,
    ],
];
```

### 2. 通过环境变量启用

```bash
export OTEL_ENABLED=true
export OTEL_SERVICE_NAME=ip-server
export OTEL_EXPORTER_OTLP_ENDPOINT=http://127.0.0.1:4318
```

即可看到 HTTP 入站、数据库、Redis（若启用缓存）、HTTP 出站的 trace 与 metrics。

更多配置项见 [配置指南](./configuration)。

## 本地可观测性栈

文档参考的本地采集链路（`deploy/otel/docker-compose.yml`：collector + VictoriaMetrics +
VictoriaTraces，可选 `deps` profile 提供 MySQL/Redis）**当前不在本仓库中**，
请在有该目录的部署分支/配套仓库执行；本节命令按其文件结构编写，供自行搭建时对照：

- `otel/opentelemetry-collector-contrib`：接收 OTLP（4317 gRPC / 4318 HTTP）
- `victoriametrics/victoria-metrics`（8428）：存 metrics
- `victoriametrics/victoria-traces`（9428）：存 traces
- 可选 `deps` profile：MySQL（13306）/ Redis（16379），供本地联调

```bash
# 主栈
docker compose -f deploy/otel/docker-compose.yml up -d

# 带依赖（mysql/redis）
docker compose -f deploy/otel/docker-compose.yml --profile deps up -d
```

**查询路径**：

```bash
# traces：服务列表 / span 名称分布 / Web UI
curl -s "http://127.0.0.1:9428/select/jaeger/api/services"
curl -s "http://127.0.0.1:9428/select/jaeger/api/services/<service>/operations"
# 浏览器打开 http://127.0.0.1:9428/select/vmui/

# metrics：PromQL
curl -s "http://127.0.0.1:8428/api/v1/query" --get --data-urlencode 'query=db_client_operations_total'

# 采集链路是否正常：看 collector 日志（出现 Exporting failed 即写入端异常）
docker compose -f deploy/otel/docker-compose.yml logs collector
```

端到端演示（DB + Redis + HTTP 出/入站）见 `examples/otel-demo/`
（**该示例目录不在本仓库**，位于配套示例仓库，含运行与验证命令）。
真实项目（RPC 服务端 + 客户端，含业务自定义埋点）的接入案例见
[接入案例：ip-server 与 ip-server-client](./ip-server-example)。

## 指标清单

指标名遵循 OpenTelemetry [语义约定](https://opentelemetry.io/docs/specs/semconv/)：

| 指标 | 类型 | 单位 | 维度 |
|------|------|------|------|
| `http.server.request.duration` | histogram | s | method、route、status_code |
| `http.server.requests` | counter | {request} | 同上 |
| `http.client.request.duration` | histogram | s | method、server.address、status_code |
| `http.client.requests` | counter | {request} | 同上 |
| `db.client.operation.duration` | histogram | s | db.system.name、db.operation.name |
| `db.client.operations` | counter | {operation} | 同上 |

> 旧版语义约定的 `http.server.duration` / `http.client.duration` 已废弃，
> 由 `http.server.request.duration` / `http.client.request.duration` 取代。

## Span 命名与属性

| 场景 | span 名 | 关键属性 |
|------|---------|---------|
| HTTP 入站 | `{METHOD} {归一化路径}`（数字/UUID 段替换为 `{id}`） | `http.request.method`、`url.path`、`url.scheme`、`http.response.status_code` |
| HTTP 出站 | `{METHOD} {host}` | `http.request.method`、`url.full`（已去 userinfo）、`server.address`、`server.port`、`http.response.status_code` |
| 数据库 | `{OPERATION} on {driver}`（如 `SELECT on mysql`） | `db.system` / `db.system.name`、`db.operation.name`、`db.statement` / `db.query.text`、`error.type` |
| Redis | 命令名大写（如 `SETEX`） | `db.system` / `db.system.name` = `redis`、`db.operation.name`、`server.address`、`server.port` |
| RPC 客户端 | `{ShortService}/{method}` | `rpc.system.name`、`rpc.service`、`rpc.method`、`server.address` |

失败 span 会设置 `Error` 状态、记录异常事件并写入 `error.type`。

## 常驻进程：请求生命周期事件与自动冲刷

PHP 没有常驻定时线程，OpenTelemetry 的 `BatchSpanProcessor` 定时刷新在 PHP 里
**不会自动触发**，指标也只在被记录时才惰性调度导出。于是常驻进程
（Swoole / FrankenPHP）里若不在请求边界冲刷，span 与业务指标会一直滞留到
进程退出。

框架的做法是**把冲刷挂到 runtime 的请求生命周期事件上**：

| 事件 | 时机 | 用途 |
|---|---|---|
| `kuiper\runtime\event\RequestStarted` | 请求进入应用前 | 请求级初始化 |
| `kuiper\runtime\event\RequestFinished` | 应用处理完（成功或异常） | 请求级收尾、冲刷可观测数据 |

三种 runtime 都会分发这两个事件，语义一致：

| 运行方式 | runtime | 事件来源 |
|---|---|---|
| `php -S` / `php-fpm` / FrankenPHP classic | `kuiper\runtime\Psr15Runner` | 每次 `run()` |
| `SERVER_MODE=swoole` | `kuiper\runtime\SwooleHttpRunner` | worker 内的 `onRequest` |
| `SERVER_MODE=frankenphp`（worker 模式） | `kuiper\runtime\FrankenPhpWorkerRunner` | worker 循环 |

事件对象带 `request`、`runtime`（`php` / `swoole` / `frankenphp`），
`RequestFinished` 还带 `response`、`exception` 与处理耗时（秒）。

### 自动冲刷

`kuiper\otel\event\FlushTelemetryOnRequest` 监听 `RequestFinished`，
在每个请求结束时把 span、指标与日志同步发出去；该监听器由
`OtelConfiguration` 自动注册（总开关或 logs 信号任一开启即生效），业务无需配置。

```php
// 业务只管埋点，不用自己 flush
$this->counter->add(1, ['result' => 'success']);
$this->telemetry->tracer('my.app')->spanBuilder('do.work')->startSpan()->end();
```

命令行等短进程没有请求生命周期事件，由进程退出时的 shutdown 兜底冲刷。

### 自己接生命周期事件

```php
use kuiper\event\EventSubscriberInterface;
use kuiper\runtime\event\RequestFinished;

final class RequestAudit implements EventSubscriberInterface
{
    public function getSubscribedEvents(): array
    {
        return [RequestFinished::class];
    }

    public function __invoke(object $event): void
    {
        if ($event instanceof RequestFinished) {
            // $event->getDuration()、$event->getException()、$event->getRuntime()
        }
    }
}
```

注册到 `application.listeners` 或 `application.bootstrap_listeners` 即可
（也支持 `#[EventListener]` attribute，需要一个类对应一个事件）。

> 事件分发失败只记日志，不影响请求响应。
>
> 不通过 kuiper runtime 启动的应用（如自建入口）没有生命周期事件，
> 自行调用 `$telemetry->flush()` 冲刷；`flush()` 是同步导出（会等待 collector
> 响应），高频场景请自己做节流。

### 没有请求边界的常驻 worker（pcntl / 队列消费者）

消息队列 worker、调度器这类 pcntl 常驻进程**没有 HTTP 请求边界**，
`RequestFinished` 事件不会分发，接入 OTel 要自己兜三件事：

| 事项 | 做法 |
|---|---|
| **拿到实例** | 进程内有 DI 容器就注入 `Telemetry` Bean；拿不到容器的遗留代码用静态门面 `Telemetry::getInstance()`（`setInstance()` 由容器装配时调用，应用不要手动调），用 `Telemetry::isEnabled()` 判开关 |
| **冲刷责任** | 没有请求事件可挂，自己定时冲刷：`Swoole\Timer::tick` / 信号量 / 每处理 N 个任务调一次 `$telemetry->flush()`（同步导出，会等待 collector 响应，注意节流） |
| **fork 出的 worker** | 静态实例随进程复制；`Telemetry` Bean 创建时注册的 `register_shutdown_function` 会在进程退出时兜底 flush + shutdown，短命 worker 依赖它即可；长命 worker 仍在主循环里定期 `flush()`，否则 span 会滞留到进程退出才导出 |

::: tip 跨进程接续 trace
投递端把 `injectIntoCarrier()` 的结果（`traceparent`）写进消息属性，消费端用
`propagator()->extract($carrier)` 接续；没有活动 span 时 `traceparent` 为
`null`（消费端自起新 trace，链路断开但不影响正确性）。
:::

## 下一步

- [配置指南](./configuration)：全部环境变量与配置项
- `examples/otel-demo/`：端到端可运行示例（不在本仓库，见配套示例仓库）
