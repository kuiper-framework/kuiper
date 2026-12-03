# 从 v0.8 迁移到内置 OTel

v0.8 里可观测性由两个**独立包**承担：`kuiper/metrics`（Statsd / Prometheus 上报）与
`kuiper/tracing-client`（OpenTracing + Jaeger 上报）。v0.9 把两者合并为**内置的
`kuiper/otel`** 包——基于 OpenTelemetry PHP SDK，trace 与 metric 走同一条 OTLP 链路。

本页给出从 0.8 升级到 0.9 的实际路径：依赖变化、配置映射、上报链路差异，以及常用场景的
代码对照。

::: tip 适用范围
面向**从 0.8 升级到 0.9 的应用**（典型如依赖 `kuiper/tracing-client` 的
admin-center 一类服务）。若你是从 0.8.0 之前更早的版本升级，先看
[迁移指南](/guide/migration-v0.9)。
:::

## 一、包与依赖变化

| v0.8 | v0.9 | 说明 |
|---|---|---|
| `kuiper/tracing-client`（`kuiper\tracing\*`，OpenTracing API） | `kuiper/otel`（`kuiper\otel\*`） | 包名与命名空间都变 |
| `kuiper/metrics`（`kuiper\metrics\*`，domnikl/statsd） | `kuiper/otel`（同上） | 两包合一 |
| `opentracing/opentracing ^1.0` | `open-telemetry/sdk ^1.18` + `open-telemetry/exporter-otlp ^1.6` | 换用 OTel SDK |

```bash
# 移除
composer remove kuiper/tracing-client kuiper/metrics

# 引入
composer require kuiper/otel
```

依赖变化带来的三点差异：

1. **API 不再兼容 OpenTracing**：0.8 的 `Tracer` / `Scope` / `SpanContext` 等类全部消失，
   改用 OTel 的 `TracerInterface` / `Span` / `SpanContext`；
2. **埋点装配从"手动 append"变为"自动挂载"**：0.8 里 `TracingConfiguration` 手动往
   `application.web.middleware` / `application.listeners` 等处 append 埋点类，0.9 由
   `OtelConfiguration` 统一注册，被观测的包自己装配（详见下文第三节）；
3. **上报通道统一为 OTLP**：0.8 的 Jaeger agent 与 Statsd 两条独立通道，0.9 合并为
   一条 OTLP HTTP 通道（详见第二节）。

## 二、配置映射

### 2.1 服务名与采样

| v0.8 配置 | v0.8 环境变量 | v0.9 配置 | v0.9 环境变量 |
|---|---|---|---|
| `application.tracing.service_name` | `TRACING_SERVICE_NAME` | `application.otel.service_name` | `OTEL_SERVICE_NAME` |
| `application.tracing.sampler.type` | `TRACING_SAMPLER_TYPE` | — | — |
| `application.tracing.sampler.param` | `TRACING_SAMPLER_PARAM` | `application.otel.traces.sampler_arg` | `OTEL_SAMPLER_ARG` |
| `application.tracing.enabled` | `TRACING_ENABLED` | `application.otel.enabled` | `OTEL_ENABLED` |
| `application.tracing.tags` | `TRACING_TAGS` | — | — |
| — | — | `application.otel.service_version` | `OTEL_SERVICE_VERSION` |

采样语义的变化需要留意：

- 0.8 的采样器是 **Jaeger 语义**：`type` 取 Jaeger 常量
  （`Jaeger\SAMPLER_TYPE_CONST` 全采 / 全不采、`Jaeger\SAMPLER_TYPE_PROBABILISTIC`
  按比例采），`param` 是布尔或 0.0~1.0 的浮点；
- 0.9 只有一种采样器：**`ParentBased` + `TraceIdRatioBased`**，`OTEL_SAMPLER_ARG` 是
  0.0~1.0 的比例（默认 `1.0` 全采）。「全采 / 全不采」对应 `OTEL_SAMPLER_ARG=1.0` /
  `OTEL_SAMPLER_ARG=0.0`。

```bash
# v0.8
TRACING_ENABLED=true
TRACING_SERVICE_NAME=admin-center
TRACING_SAMPLER_TYPE=probabilistic
TRACING_SAMPLER_PARAM=0.5
TRACING_REPORTING_URL=http://jaeger-agent:6831

# v0.9
OTEL_ENABLED=true
OTEL_SERVICE_NAME=admin-center
OTEL_SAMPLER_ARG=0.5
OTEL_EXPORTER_OTLP_ENDPOINT=http://otel-collector:4318
```

> `OTEL_SERVICE_NAME` **启用时必填**：缺省直接抛异常。0.8 的 `TRACING_SERVICE_NAME`
> 缺省是 `null`（能启动，只是没有服务名），升级时不要漏配。

### 2.2 上报端点

| v0.8 | v0.9 |
|---|---|
| `application.tracing.reporting_url`（`TRACING_REPORTING_URL`）→ Jaeger agent | `application.otel.exporter.endpoint`（`OTEL_EXPORTER_OTLP_ENDPOINT`）→ OTLP collector |
| — | `OTEL_EXPORTER_OTLP_PROTOCOL`：仅支持 `http/protobuf`（配成 `grpc` 直接抛异常） |
| — | `OTEL_EXPORTER_OTLP_HEADERS`：附加头，`key1=value1,key2=value2` |
| — | `OTEL_EXPORTER_OTLP_TIMEOUT`：导出超时（毫秒，默认 `10000`） |

端点只填 origin 即可：未带路径时自动补 `/v1/traces`（trace）与 `/v1/metrics`（metric）。

### 2.3 指标：Statsd / Prometheus → OTLP metrics

这是 0.8 → 0.9 变化最大的一块：**0.8 的指标是「应用直接推给后端」，
0.9 的指标是「应用推给 collector，由 collector 统一转出」**。

| v0.8 配置 | v0.8 环境变量 | v0.9 对应 |
|---|---|---|
| `application.metrics.statsd.enabled` | `METRICS_STATSD_ENABLED` | `application.otel.metrics.enabled`（`OTEL_METRICS_ENABLED`） |
| `application.metrics.statsd.host` | `METRICS_STATSD_HOST` | `OTEL_EXPORTER_OTLP_ENDPOINT`（换成 collector 地址） |
| `application.metrics.statsd.port`（默认 8125） | `METRICS_STATSD_PORT` | 同上（路径自动区分 `/v1/metrics`） |
| `application.metrics.statsd.protocol`（udp / tcp） | `METRICS_STATSD_PROTOCOL` | **无对应**——OTLP 走 HTTP，不再有协议选择 |
| `application.metrics.prometheus.enabled` | `METRICS_PROMETHEUS_ENABLED` | **无对应**——0.9 不再内置 Prometheus 端点 |
| `application.metrics.prometheus.endpoint`（默认 `/metrics`） | `METRICS_PROMETHEUS_ENDPOINT` | **无对应**——由 collector 侧的 Prometheus exporter 承接 |
| `application.metrics.prometheus.allow_ips` | `METRICS_PROMETHEUS_ALLOW_IPS` | **无对应**——访问控制移到 collector 侧 |
| — | — | `application.otel.metrics.export_interval_ms`（`OTEL_METRIC_EXPORT_INTERVAL_MS`，默认 `60000`） |

::: warning 指标后端要一并改造
0.9 之后 kuiper **不再暴露 `/metrics` 端点**，Prometheus 不能再直接抓应用。若仍用
Prometheus，请在 collector 侧启用 Prometheus exporter（或用 collector 的 OTLP
接收 + remote write 落库），把应用指向 collector 而不是抓应用。
:::

指标语义上的两点差异：

- 0.8 的 `Timer`（耗时）在 0.9 侧对应 **Histogram**（`createHistogram` + `record`），
  单位统一用秒；0.8 的 `Gauge` 对应 **UpDownCounter**（增减计数语义），
  OTel 没有「瞬时值 gauge」，需要瞬时值的场景请用 Histogram 的 last-value 聚合；
- 0.8 的标签（tags）在 0.9 侧是 **attributes**（键值对），命名与含义一致，但
  Statsd 的点号分隔标签名（`a.b.c`）在 OTLP 里要写成扁平键（`a_b_c` 或 `a.b.c` 均可，
  由 collector 的转换规则决定，**建议统一用下划线**避免歧义）。

## 三、埋点装配对照

0.8 的 `TracingConfiguration` 会**主动**往若干配置节 append 埋点类；0.9 改为
**被观测的包自己装配**——埋点类与被观测代码同包，`kuiper/otel` 未安装时整段 Bean
不注册。因此升级后通常**不需要**再手工配置中间件。

| 埋点位置 | v0.8 | v0.9 | 0.9 开关 |
|---|---|---|---|
| HTTP 客户端（Guzzle） | `kuiper\tracing\middleware\httpclient\TraceGuzzleRequest` | `kuiper\otel\middleware\TraceGuzzleRequest` | `OTEL_INSTRUMENTATION_HTTP_CLIENT_ENABLED` |
| Web 入站 | `kuiper\tracing\middleware\web\TraceWebRequest` | 自动（`http_server` 埋点） | `OTEL_INSTRUMENTATION_HTTP_SERVER_ENABLED` |
| RPC 客户端 | `kuiper\tracing\middleware\rpc\TraceClientRequest` | `kuiper\otel\...\TraceRpcClient` | `OTEL_INSTRUMENTATION_RPC_ENABLED` |
| RPC 服务端 | `kuiper\tracing\middleware\rpc\TraceServerRequest` | `kuiper\otel\...\TraceRpcServer` | `OTEL_INSTRUMENTATION_RPC_ENABLED` |
| 数据库查询 | `kuiper\tracing\listener\TraceDbQuery`（listener） | `kuiper\otel\...\TraceDbQuery`（listener） | `OTEL_INSTRUMENTATION_DB_ENABLED` |
| Redis | — | `kuiper\otel\redis\TracingRedis` | `OTEL_INSTRUMENTATION_REDIS_ENABLED` |
| 请求结束冲刷 | 需自行处理 | `kuiper\otel\event\FlushTelemetryOnRequest` | 自动注册 |

**0.8 的手工 append 全部可以删掉**，例如：

```php
// v0.8：application.web.middleware 里手动 append TraceWebRequest
// v0.9：无需配置——web 包自己装配 http_server 埋点
```

命名 HTTP 客户端在 0.9 仍需显式声明（默认客户端自动挂载，其余客户端要自己加）：

```php
'application' => [
    'http_client' => [
        'default' => ['middleware' => [kuiper\otel\middleware\TraceGuzzleRequest::class]],
        'my-client' => ['middleware' => [kuiper\otel\middleware\TraceGuzzleRequest::class]],
    ],
],
```

## 四、代码对照

### 4.1 手动 span

0.8（OpenTracing 风格，全局 `Tracer`）：

```php
use kuiper\tracing\Tracer;

$scope = Tracer::get()->startActiveSpan('myOperation', ['app.user_id' => $userId]);
try {
    // 业务逻辑
} finally {
    $scope->close();
}
```

0.9（OTel SDK 入口）：

```php
use kuiper\otel\Telemetry;

$telemetry = Telemetry::getInstance();
$span = $telemetry->tracer('app')->spanBuilder('myOperation')
    ->setAttribute('app.user_id', $userId)
    ->startSpan();
$scope = $span->activate();
try {
    // 业务逻辑
} finally {
    $scope->detach();
    $span->end();
}
```

对应关系：

| 0.8 | 0.9 |
|---|---|
| `Tracer::get()` | `Telemetry::getInstance()->tracer('app')` |
| `startActiveSpan($name, $tags)` | `->spanBuilder($name)->startSpan()` + `->activate()` |
| `$scope->close()` | `$scope->detach()` + `$span->end()` |
| tags（`['k' => 'v']`） | attributes（`->setAttribute()` / `->setAttributes()`） |
| 异常只记录 message | 需显式 `recordException()` + `setStatus(StatusCode::STATUS_ERROR)` |

::: warning 异常语义要自己补
0.9 的 `Span::end()` **不会**自动把异常标成错误状态。0.8 的实现里错误状态是自动带上的，
迁到 0.9 后若不显式复刻这两步，链路上的错误就丢了：

```php
try {
    // 业务逻辑
} catch (\Throwable $e) {
    $span->recordException($e);
    $span->setStatus(StatusCode::STATUS_ERROR, $e->getMessage());
    throw $e;
} finally {
    $span->end();
}
```
:::

### 4.2 手动指标

0.8：

```php
use kuiper\metrics\Metrics;

Metrics::counter('orders.total', ['channel' => 'web'])->inc(1);
Metrics::timer('order.cost')->start();
// ... 业务逻辑
Metrics::timer('order.cost')->stop();
```

0.9：

```php
use kuiper\otel\Telemetry;

$telemetry = Telemetry::getInstance();
$telemetry->meter('app')->createCounter('orders.total')->add(1, ['channel' => 'web']);
$telemetry->meter('app')->createHistogram('order.cost')->record($elapsedSeconds);
```

对应关系：

| 0.8 | 0.9 |
|---|---|
| `Metrics::counter($name, $tags)->inc($n)` | `meter()->createCounter($name)->add($n, $attrs)` |
| `Metrics::gauge($name, $tags)->set($v)` | `meter()->createUpDownCounter($name)->add($delta, $attrs)`（增量语义） |
| `Metrics::timer($name)->start()/stop()` | `meter()->createHistogram($name)->record($seconds, $attrs)` |

::: tip 埋点开关会短路
`OTEL_METRICS_ENABLED=false`（或 `OTEL_ENABLED=false`）时 meter 是 Noop，`add()` /
`record()` 调用不产生任何上报，但**代码仍会执行**——需要自己加
`$telemetry->isMetricsEnabled()` 判断的场景（如高基数标签的构造）可借此避免无谓开销。
:::

### 4.3 跨进程上下文

0.8 用 `TRACING_DEBUG_ID_HEADER`（默认 `tracing-debug-id`）传递调试上下文；0.9 走标准的
W3C `traceparent`：

```php
// 0.9：注入到出站请求头
$carrier = $telemetry->injectIntoCarrier();
// ['traceparent' => '00-<trace-id>-<span-id>-01', ...]

// 0.9：从入站请求头提取
$context = $telemetry->propagator()->extract($request->getHeaders());
```

::: warning 无活动 span 时 `traceparent` 为 `null`
`injectIntoCarrier()` 在没有活动 span 时返回的 `traceparent` 是 `null`（不是空串）。
此时跨进程 trace 会**静默断开**——下游自起新 trace，行为正确但排查困难。
若发现链路断裂，先确认发起端当时是否有活动 span。
:::

## 五、迁移检查清单

1. `composer remove kuiper/tracing-client kuiper/metrics` + `composer require kuiper/otel`；
2. 删除 0.8 里手动 append 的埋点中间件 / listener 配置（web / rpc / tars / httpclient）；
3. 环境变量按第二节对照表逐项改名，注意 **`OTEL_SERVICE_NAME` 必填**；
4. 采样从 Jaeger 采样器改为 `OTEL_SAMPLER_ARG` 比例；
5. 部署侧把 Jaeger agent / Statsd 换成（或并存）OTLP collector；
6. 若用 Prometheus，改由 collector 侧承接——**应用不再暴露 `/metrics`**；
7. 业务代码里的手动埋点按第四节改写，注意**异常状态要显式复刻**；
8. 用 [本地可观测性栈](/modules/otel/#本地可观测性栈) 验证：collector 日志无
   `Exporting failed`，traces 列表能看到 span，metrics 能查到指标。

配置项全量清单见 [配置指南](/modules/otel/configuration)；
`Telemetry` 门面方法（`startSpan` / `recordCounter` 等，已标记 `@deprecated`）与
SDK 正式入口的逐条对照见[配置指南的迁移对照表](/modules/otel/configuration#telemetry-门面方法迁移对照-deprecated)。
