# OTel 配置指南

## 配置来源

`OtelConfiguration` 启动时把环境变量默认值合并到 `application.otel` 配置节
（`mergeWhenAbsent`，应用配置文件里的显式配置优先级更高）：

```php
<?php

declare(strict_types=1);

return [
    'application' => [
        'otel' => [
            'enabled' => true,
            'service_name' => 'ip-server',
            'service_version' => '1.0.0',
            'exporter' => [
                'endpoint' => 'http://otel-collector:4318',
                'protocol' => 'http/protobuf',
                'headers' => null,
                'timeout' => 10000,
            ],
            'traces' => [
                'enabled' => true,
                'sampler_arg' => 1.0,
            ],
            'metrics' => [
                'enabled' => true,
                'export_interval_ms' => 60000,
            ],
            'logs' => [
                'enabled' => true,
                'level' => 'warning',
            ],
            'instrumentation' => [
                'db' => true,
                'redis' => true,
                'http_server' => true,
                'http_client' => true,
                'rpc' => true,
            ],
        ],
    ],
];
```

## 环境变量

| 环境变量 | 对应配置 | 默认值 | 说明 |
|---------|---------|--------|------|
| `OTEL_ENABLED` | `application.otel.enabled` | `false` | 总开关，控制 traces/metrics 信号与全部埋点挂载。关闭时这两个信号关闭（logs 信号不受影响，见「信号开关组合」） |
| `OTEL_SERVICE_NAME` | `...service_name` | 无 | 服务名；**任一信号开启时必填**（总开关或 logs 任一开启），缺省直接抛异常 |
| `OTEL_SERVICE_VERSION` | `...service_version` | 无 | 服务版本（写入 `service.version` 资源属性） |
| `OTEL_EXPORTER_OTLP_ENDPOINT` | `...exporter.endpoint` | `http://127.0.0.1:4318` | OTLP HTTP 端点；未带路径时自动补 `/v1/traces`、`/v1/metrics` |
| `OTEL_EXPORTER_OTLP_PROTOCOL` | `...exporter.protocol` | `http/protobuf` | 仅支持 `http/protobuf`；配置成 `grpc` 等直接抛异常 |
| `OTEL_EXPORTER_OTLP_HEADERS` | `...exporter.headers` | 无 | 附加 HTTP 头，格式 `key1=value1,key2=value2` |
| `OTEL_EXPORTER_OTLP_TIMEOUT` | `...exporter.timeout` | `10000` | 导出请求超时（毫秒） |
| `OTEL_TRACES_ENABLED` | `...traces.enabled` | `true` | 是否采集 trace；关闭后 tracer 为 Noop |
| `OTEL_SAMPLER_ARG` | `...traces.sampler_arg` | `1.0` | 采样率 0.0~1.0（`ParentBased` + `TraceIdRatioBased`） |
| `OTEL_METRICS_ENABLED` | `...metrics.enabled` | `true` | 是否采集 metrics；关闭后 meter 为 Noop |
| `OTEL_METRIC_EXPORT_INTERVAL_MS` | `...metrics.export_interval_ms` | `60000` | 指标导出间隔（毫秒，惰性节流） |
| `OTEL_LOGS_ENABLED` | `...logs.enabled` | `false` | 是否启用 logs 信号（见下文「Logs 信号」）；独立于总开关（见「信号开关组合」），默认关闭避免无谓的 OTLP 流量 |
| `OTEL_LOGS_LEVEL` | `...logs.level` | `warning` | 进 OTel 的最低日志级别（Monolog 级别名，大小写不敏感）；非法值直接抛配置异常 |
| `OTEL_INSTRUMENTATION_DB_ENABLED` | `...instrumentation.db` | `true` | 数据库埋点 |
| `OTEL_INSTRUMENTATION_REDIS_ENABLED` | `...instrumentation.redis` | `true` | Redis 埋点（`\Redis` Bean 自动换为 `TracingRedis`） |
| `OTEL_INSTRUMENTATION_HTTP_SERVER_ENABLED` | `...instrumentation.http_server` | `true` | HTTP 入站埋点 |
| `OTEL_INSTRUMENTATION_HTTP_CLIENT_ENABLED` | `...instrumentation.http_client` | `true` | HTTP 出站埋点（默认 Guzzle 客户端自动挂载） |
| `OTEL_INSTRUMENTATION_RPC_ENABLED` | `...instrumentation.rpc` | `true` | RPC 客户端埋点 |

## 启用方式

### 前提：容器里注册了相关配置类

```php
// src/container.php
'configuration' => [
    kuiper\logger\LoggerConfiguration::class,
    kuiper\event\EventConfiguration::class,       // 事件分发（DB 监听器依赖）
    kuiper\db\DbConfiguration::class,             // 数据库埋点依赖
    kuiper\cache\CacheConfiguration::class,       // Redis 埋点依赖
    kuiper\http\client\HttpClientConfiguration::class, // HTTP 出站埋点依赖
    kuiper\otel\OtelConfiguration::class,
    // ...
],
```

`OtelConfiguration` 会在启用时自动完成埋点挂载，应用代码无需改动：

`kuiper/otel` 自身负责挂载 5 处：

1. `kuiper\otel\middleware\TraceWebRequest` 插入 `application.web.middleware` 最前（最外层）；
2. `kuiper\otel\middleware\TraceGuzzleRequest` 追加到 `application.http_client.default.middleware`；
3. `kuiper\otel\redis\TracingRedis` 替换 `\Redis` Bean 的连接；
4. `kuiper\otel\event\FlushTelemetryOnRequest` 追加到 `application.listeners`（请求结束自动冲刷）；
5. logs 信号开启时，把 `OtelLogHandler` 挂到 root logger（见下文「Logs 信号」）。

其余埋点由**被观测的包自己装配**（它们与埋点类同包，`kuiper/otel` 未安装时整段 Bean 不注册）：

- `kuiper/rpc`：`TraceRpcClient` 追加到 `application.rpc.default.middlewares`；
  `TraceRpcServer` **插入最前**到 `application.rpc.server.middleware`（代码用 `array_unshift`）；
- `kuiper/db`：`TraceDbQuery` 追加到 `application.listeners`（监听 `StatementQueriedEvent`）；
- `kuiper/logger`：识别 root logger 的 `'otel'` handler 类型（见下文「Logs 信号」）。

### 请求结束时自动冲刷

`Telemetry` Bean 创建时会注册 `register_shutdown_function`，
请求/进程结束时自动 flush 缓冲的 span、剩余指标与待导出的日志，
不需要业务代码手动调用。
长驻进程（Swoole/FrankenPHP worker）在进程退出时冲刷。

## 信号开关组合

logs 信号**独立于总开关**：`application.otel.logs.enabled` 单独开启即可把日志
导出到 Collector，不隐含开启 traces/metrics；总开关 `application.otel.enabled`
控制 traces/metrics 信号与全部埋点挂载（中间件、Redis 连接、事件监听器）。

| `application.otel.enabled` | `application.otel.logs.enabled` | traces | metrics | logs | 说明 |
|---|---|---|---|---|---|
| `true` | `true` | 采集 | 采集 | 导出 | 完整可观测性（推荐） |
| `false` | `true` | 关闭 | 关闭 | 导出 | 只导出日志，不产生 trace/metric 流量 |
| `true` | `false` | 采集 | 采集 | 关闭 | 只采集 trace/metric |
| `false` | `false` | 关闭 | 关闭 | 关闭 | OTel 完全关闭，零开销 |

组合规则：

- **任一信号开启都必须配置 `service_name`**（`OTEL_SERVICE_NAME`），缺省在启动期
  抛可读的配置异常（`启用 OTel logs（application.otel.logs.enabled）必须配置
  service_name`）；
- 总开关关闭时，traces/metrics 的单独开关（`OTEL_TRACES_ENABLED` /
  `OTEL_METRICS_ENABLED`）不生效——它们只在总开关开启时有意义；
- 只开 logs 信号时，root logger 仍会自动挂上 `OtelLogHandler`（日志照常写文件/
  控制台，同时镜像到 OTel），但不会挂任何 trace 埋点（HTTP 入站/出站、Redis）；
- 只开 logs 信号时 `Telemetry::isStarted()` 仍为 `false`（总开关关闭），
  `Telemetry::isLogsEnabled()` 为 `true`——判断 logs 是否生效请用后者；
- root logger 里显式声明 `['type' => 'otel']` 是自动挂载的显式写法，
  同样要求 `application.otel.logs.enabled=true`；只声明不开开关会在启动期给出
  可读报错，不会再抛裸 `InvalidDefinition`。

> 历史上 `logs.enabled=true` 而 `enabled=false` 会让容器启动失败
> （logger 自动挂载的 handler 解析不到 `LoggerProvider` Bean，
> `get(LoggerInterface)` 抛 `InvalidDefinition`）。现在两个开关解耦，
> 该组合按上表第二行正常工作。

## Logs 信号（日志导出）

logs 信号把 Monolog 日志转成 OTel LogRecord 并用 OTLP 导出到 Collector，
业务代码照旧写 `$logger->info(...)`，不需要改任何调用方式。

### 开启

```bash
OTEL_ENABLED=true
OTEL_SERVICE_NAME=ip-server
OTEL_LOGS_ENABLED=true
OTEL_LOGS_LEVEL=warning      # 进 OTel 的最低级别，默认 warning
```

只导出日志、不采集 trace/metric 时**不必**开总开关（logs 信号独立于总开关，
见「信号开关组合」）：

```bash
OTEL_ENABLED=false           # 或不设置
OTEL_SERVICE_NAME=ip-server
OTEL_LOGS_ENABLED=true
```

`application.otel.logs.enabled` 打开后：

- `kuiper/otel` 装配 `LoggerProvider`（`BatchLogRecordProcessor` + OTLP 导出器，
  批量与调度参数用 SDK 默认值），并把 `OtelLogHandler` 挂到 root logger；
- root logger 的 handler 级别取 `application.otel.logs.level`（Monolog 级别名，
  大小写不敏感；非法值在启动时抛配置异常，不会静默落回默认）。

> 布尔配置项请写真布尔值（`true` / `false`）：配置文件里的 `'true'` 字符串
> 不会被当成开启（与 `application.otel.enabled` 等既有开关的判定方式一致）。

也可以在 root logger 的 handlers 里显式声明 `'otel'` 类型（自动挂载的显式写法，
同样要求 `application.otel.logs.enabled=true`）：

```php
'application' => [
    'logging' => [
        'loggers' => [
            'root' => [
                'handlers' => [
                    ['type' => 'otel'],
                ],
            ],
        ],
    ],
],
```

### 端点与资源

- **端点复用** `application.otel.exporter.endpoint`：未带路径时自动补 `/v1/logs`，
  带了 `/v1/traces`、`/v1/metrics` 等信号路径时按信号替换末段；自定义路径原样使用。
- **资源复用** traces/metrics 的同一份 `ResourceInfo`（`service.name`、
  `service.version` 等属性一致）。
- **headers / timeout** 同样取 `application.otel.exporter.*`。

### 日志内容

| 内容 | 来源 |
|------|------|
| severityNumber / severityText | Monolog 级别经 SDK 的 PSR-3 映射表换算（如 `warning` → 13） |
| body | handler 链上游格式化后的消息（去掉行尾换行） |
| `log.channel` | Monolog 的 channel |
| `log.context` / `log.extra` | 日志上下文与 extra 的 JSON 摘要（为空时不写入该属性） |
| `exception.type` / `exception.message` / `exception.stacktrace` | `context['exception']`（Throwable）映射的 semconv 结构化属性，见下文「异常日志」 |
| trace_id / span_id / trace_flags | 当前 OTel Context 里的 span（挂在日志的一级字段上，不是普通属性） |

### 异常日志

业务 `try/catch` 后按 monolog 约定把异常放进 context（`$logger->error('...', ['exception' => $e])`）时，
`OtelLogHandler` 会把异常提升为 OTel 稳定语义约定（semconv）的结构化属性——**同一条 OTLP 记录**
同时携带格式化的 body 与可检索的异常字段：

| 属性 | 内容 |
|------|------|
| `exception.type` | 异常的动态类型（完全限定类名，`get_class($e)`） |
| `exception.message` | `$e->getMessage()` |
| `exception.stacktrace` | `$e->getTraceAsString()`，完整多行字符串（单属性值允许多行） |
| `exception.previous.<N>.type` / `.message` / `.stacktrace` | previous 异常链按深度展开，N 从 0 起（直接 cause 为 0），最多 5 级 |

分析方可以按 `exception.type` / `exception.message` 直接做检索与聚合（如
`exception.type="App\\Exception\\OrderNotFound"`），不再依赖堆栈文本匹配。

**与 fluent-bit 多行切分的对比**：容器 stdout 里的异常堆栈是紧随日志行的多行文本，
fluent-bit 侧需要 multiline parser 按正则识别堆栈续行并合并成单条——识别失败时堆栈
被拆成多条互不关联的记录，异常类名/消息混在正文里无法作为独立字段过滤。异常日志改走
OTel logger 后，堆栈作为 `exception.stacktrace` 属性随单条记录直采，不经过 stdout
多行合并这一步，结构化字段天然可用。

**截断策略**：

- 单属性值上限 **8KB**（`ExceptionAttributeMapper::MAX_ATTRIBUTE_BYTES`）：OTel SDK 默认不限制
  属性值长度，超长堆栈会把 OTLP 报文撑到后端缓冲上限（Collector/Loki 等常见单条上限
  在 8KB~64KB），导出前先行截断保证单条记录大小可控；
- 截断按字节计（`mb_strcut`，UTF-8 多字节字符不会截半），末尾追加 `...[truncated]`
  标记，分析方据此识别非完整堆栈；
- previous 链最多展开 **5 级**（`ExceptionAttributeMapper::MAX_PREVIOUS_DEPTH`），超出部分丢弃（链超长通常是
  异常包装循环的代码缺陷，5 级足够定位根因）；
- **body 不做截断**（保持 handler 链格式化后的完整消息）；`exception.type` 是类名、
  不需要截断。

**取舍与注意**：

- semconv 没有为异常链定义标准属性，`exception.previous.<N>.*` 是自造键（保持
  `exception.*` 命名空间）；备选方案是把链以 "Caused by" 风格并入 stacktrace 文本，
  那会丢掉链上异常的结构化检索能力，故选序号属性，代价是属性数量随链深增长（已封顶）；
- 识别到 `context['exception']` 后该键会从 `log.context` 的 JSON 摘要中剔除
  （exception.* 属性优先），同一份异常不会在属性里出现两份；`context['exception']`
  不是 Throwable（写错类型）时不做识别，原样留在摘要里；
- `exception.message` 按语义约定提示可能包含敏感信息（原样携带异常消息），
  采集侧注意脱敏策略；
- body、severity 映射与「失败处理」的异常吞掉语义不受异常属性影响。

实现见 [`otel/src/log/ExceptionAttributeMapper.php`](https://github.com/kuiper-framework/kuiper/blob/v0.9/otel/src/log/ExceptionAttributeMapper.php)
与 [`otel/src/log/OtelLogHandler.php`](https://github.com/kuiper-framework/kuiper/blob/v0.9/otel/src/log/OtelLogHandler.php)。

### 失败处理

- handler 内的任何异常（导出通道故障、Provider 已关闭等）都会被吞掉，
  **可观测性不会破坏业务日志**；
- 冲刷失败（`Telemetry::flushLogs()`）只返回 `false`，不抛异常；
- PHP 没有常驻定时线程，批量处理器不会自动导出：日志在请求结束
  （`FlushTelemetryOnRequest`）或进程退出时随 span、指标一起导出。

### 包依赖方向

handler 实现（`kuiper\otel\log\OtelLogHandler`）放在 `kuiper/otel` 包：
`otel → monolog` 是自底向上的依赖，而 `logger`（L1）反向依赖 `otel`（L4）
会破坏仓库的包依赖分层。因此 `kuiper/logger` 只按**类名字符串**装配 handler，
由容器实例化——`kuiper/logger` 的 `composer.json` 里 `kuiper/otel` 只是 `suggest`，
不装 `kuiper/otel` 时 logs 功能不可用（启用会明确报错提示安装）。

### 二期计划

- 协程 Transport：当前导出走 SDK 的同步 HTTP 客户端（Swoole 协程下会阻塞 worker），
  改用 `kuiper/swoole` 的协程 HTTP 客户端属二期工作；
- 协程内的 OTel Context 隔离（当前 Context 是进程级的，协程间可能串）。

## 自定义客户端/服务如何接入埋点

### 命名 HTTP 客户端

默认客户端自动挂载中间件；通过 `application.http_client` 定义的其他客户端
需要显式声明（也可以只给部分客户端开启）：

```php
'application' => [
    'http_client' => [
        'default' => [
            'middleware' => [kuiper\otel\middleware\TraceGuzzleRequest::class],
        ],
        'my-client' => [
            'middleware' => [kuiper\otel\middleware\TraceGuzzleRequest::class],
        ],
    ],
],
```

### RPC 客户端

`application.rpc.default.middlewares` 对所有 RPC 客户端生效，
`application.rpc.services.&lt;name&gt;.middlewares` 可按服务覆盖：

```php
'application' => [
    'rpc' => [
        'default' => [
            'middlewares' => [kuiper\rpc\otel\TraceRpcClient::class],
        ],
        'services' => [
            ['pattern' => 'IpService', 'middlewares' => [kuiper\rpc\otel\TraceRpcClient::class]],
        ],
    ],
],
```

### 业务代码中手动埋点

```php
use kuiper\otel\Telemetry;

if (Telemetry::isEnabled()) {
    $telemetry = Telemetry::getInstance();
    $span = $telemetry->tracer('app')->spanBuilder('myOperation')
        ->setAttribute('app.user_id', $userId)
        ->startSpan();
    $scope = $span->activate();
    try {
        // 业务逻辑
    } finally {
        $span->end();
        $scope->detach();
    }
}
```

### Telemetry 门面方法迁移对照（@deprecated）

`Telemetry` 的 5 个门面方法（`startSpan` / `endSpan` / `recordCounter` /
`recordHistogram` / `currentTraceparent`）在 0.9.4 标注 `@deprecated`
（依据提交 `7da6ef47`，零生产调用方的投机性 API）。deprecated 写法与 SDK
正式入口的参数 / 语义映射并不显然，逐条对照如下（均已与 `Telemetry` 源码核对）：

| deprecated 方法 | 等价的正式写法 | 文档未提的语义点 |
|---|---|---|
| `startSpan($name, $attrs, $parentTraceparent, $spanKind, $scope)` | `$telemetry->tracer($scope)->spanBuilder($name)->setSpanKind(SpanKind::KIND_*)->setAttributes($attrs)->setParent($propagator()->extract(['traceparent' => $parent]))->startSpan()` | ① spanKind 字符串（`producer\|consumer\|server\|client\|internal`）映射到 `OpenTelemetry\API\Trace\SpanKind` 常量，未知取值旧 API 抛 `OtelException`；② 父 trace 接续需要先 `extract()`；③ 未启用追踪（`enabled=false` 或 `tracesEnabled=false`）时旧 API 返回 `null`，新写法要自己判 `isTracingEnabled()` |
| `endSpan($span, $error, $attrs)` | `$span->recordException($error); $span->setStatus(StatusCode::STATUS_ERROR, $error->getMessage()); $span->setAttribute(...); $span->end();` | 旧 API 的完整语义是这 4 步（含 `recordException` + `STATUS_ERROR`），调用方须自己复刻——漏一步，链路上的错误状态就丢了 |
| `recordCounter($name, $attrs, $value, $unit, $desc, $scope)` | `$telemetry->meter($scope)->createCounter($name, $unit, $description)->add($value, $attrs)` | 参数重排（unit / description 移位）；旧 API 在 `metricsEnabled=false` 时早退，新写法要自己判 `isMetricsEnabled()` |
| `recordHistogram($name, $value, $attrs, $unit, $desc, $scope)` | `$telemetry->meter($scope)->createHistogram($name, $unit, $description)->record($value, $attrs)` | 同上 |
| `currentTraceparent()` | `$telemetry->injectIntoCarrier()['traceparent'] ?? null` | **无活动 span 时返回 `null`**（不抛错、也不是空串）——投递端无上下文时跨进程 trace 静默断开，消费端自起新 trace：行为正确但排查困难 |

两个细分开关与旧 API 的交互（迁移到 SDK API 后，这些早退语义由调用方自己保持）：

| 开关组合 | `startSpan()` | `currentTraceparent()` | `recordCounter/recordHistogram()` |
|---|---|---|---|
| `enabled=true` 且 `tracesEnabled=true` | 正常创建 | 取当前上下文值 | 按 `metricsEnabled` 决定 |
| `enabled=true` 但 `tracesEnabled=false` | **返回 `null`** | **仍取当前上下文值** | 按 `metricsEnabled` 决定 |
| `metricsEnabled=false` | 不受影响 | 不受影响 | **早退，不记录** |

### 「OpenTelemetry SDK 是可选依赖」的说法已失效

`Telemetry` 门面方法的 docblock（连同大量 v0.9.x 时代的下游代码注释）声称
「OpenTelemetry SDK 是可选依赖，未启用时相关类甚至不在 vendor 里」。
**0.9.4 起 `open-telemetry/*`（api / context / sdk / exporter-otlp / sem-conv）
是 `kuiper/otel` 的 `require` 硬依赖**（见[版本兼容矩阵](/guide/compatibility#四、主要依赖版本区间)）。
这组「不透明 object 句柄」门面 API 存在的唯一理由（避免业务库引用不在 vendor
里的 SDK 类型）已经不成立，因此：

- 按 v0.9.3 语义设计的「门面 + 不引用 SDK 类型」代码现在**可以也应该**直接
  引用 `SpanInterface`、`SpanKind`、`StatusCode` 等 OTel 类型；
- 这也是推动外部调用方离开上一节 deprecated API 的关键信息：那个「无 SDK
  环境」从 0.9.4 起不再存在。

## ip-server / ip-server-client 接入指引

这是两个独立服务启用 trace/metrics 时需要的完整步骤。

### ip-server（服务端）

1. `src/container.php` 注册 `OtelConfiguration`（见上）；
2. 环境变量：

```bash
OTEL_ENABLED=true
OTEL_SERVICE_NAME=ip-server
OTEL_EXPORTER_OTLP_ENDPOINT=http://otel-collector:4318   # 按实际 collector 地址
# 生产建议按比例采样
OTEL_SAMPLER_ARG=0.1
```

3. HTTP 入站中间件自动生效：从请求头提取 `traceparent`，生成 SERVER span，
   并记录 `http.server.*` 指标；数据库/Redis 埋点随 `DbConfiguration` /
   `CacheConfiguration` 自动生效。

### ip-server-client（客户端）

1. 同样注册 `OtelConfiguration`，环境变量设置 `OTEL_SERVICE_NAME=ip-server-client`；
2. 出站 HTTP 调用：只要走 `HttpClientConfiguration` 的默认客户端（或按上文为
   命名客户端显式配置），`traceparent` 会自动注入请求头，ip-server 侧自动接续 trace；
3. RPC 调用：配置 `application.rpc.default.middlewares` 后，每次 RPC 调用生成
   CLIENT span；`traceparent` 写入 `RpcRequest` 的 attributes（键 `traceparent`），
   服务端自定义中间件可从 `$request->getAttribute('traceparent')` 读取并
   `TraceContextPropagator::getInstance()->extract([...])` 接续 trace。

### 接入时的注意事项（坑）

- **php -S 本地调试**：v0.9 的 `env()` 依次读取 `$_ENV`、`$_SERVER`、`getenv()`，
  内置服务器下**无需**调整 `variables_order`；也可用 `.env`（Runtime 自动加载）提供变量。
- **事件监听器依赖**：DB 埋点走 `application.listeners`，容器里必须有
  `EventConfiguration`（否则 StatementQueriedEvent 无人处理）。
- **连接池**：本机加载了 swoole 扩展时，`DbConfiguration` 需要
  `PoolConfiguration` 提供的连接池工厂，CLI/内置服务器场景同样要注册。
- **collector 端点路径**：`OTEL_EXPORTER_OTLP_ENDPOINT` 只填 origin
  （如 `http://collector:4318`）即可，信号路径自动补全；VictoriaTraces 的
  OTLP 兼容入口由 collector 配置（`/insert/opentelemetry`）。
- **VictoriaTraces 端口**：v0.13 起默认监听 10428，本地栈用
  `-httpListenAddr=:9428` 固定为文档约定端口。
- **指标导出时机**：指标按 `OTEL_METRIC_EXPORT_INTERVAL_MS` 惰性节流导出，
  请求结束时兜底 flush；CLI 一次性脚本如果中途退出异常，可能丢失最近一个
  窗口的指标（span 有 shutdown 兜底，不受影响）。
- **span 与指标的基数**：url.path 等高基数字段只进 span 不进 metrics；
  HTTP 指标维度里的 route 把数字/UUID 段归一化成 `{id}`。

## 验证

参考 `examples/otel-demo/README.md`（**该示例目录不在本仓库**，位于配套示例仓库）：
启动本地栈后依次触发 DB 查询、Redis 读写、HTTP 出站调用，并用
VictoriaTraces / VictoriaMetrics 的查询接口验证 trace 与 metrics 落库。
