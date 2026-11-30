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
| `OTEL_ENABLED` | `application.otel.enabled` | `false` | 总开关。关闭时所有 OTel Bean 不注册、零开销 |
| `OTEL_SERVICE_NAME` | `...service_name` | 无 | 服务名；**启用时必填**，缺省直接抛异常 |
| `OTEL_SERVICE_VERSION` | `...service_version` | 无 | 服务版本（写入 `service.version` 资源属性） |
| `OTEL_EXPORTER_OTLP_ENDPOINT` | `...exporter.endpoint` | `http://127.0.0.1:4318` | OTLP HTTP 端点；未带路径时自动补 `/v1/traces`、`/v1/metrics` |
| `OTEL_EXPORTER_OTLP_PROTOCOL` | `...exporter.protocol` | `http/protobuf` | 仅支持 `http/protobuf`；配置成 `grpc` 等直接抛异常 |
| `OTEL_EXPORTER_OTLP_HEADERS` | `...exporter.headers` | 无 | 附加 HTTP 头，格式 `key1=value1,key2=value2` |
| `OTEL_EXPORTER_OTLP_TIMEOUT` | `...exporter.timeout` | `10000` | 导出请求超时（毫秒） |
| `OTEL_TRACES_ENABLED` | `...traces.enabled` | `true` | 是否采集 trace；关闭后 tracer 为 Noop |
| `OTEL_SAMPLER_ARG` | `...traces.sampler_arg` | `1.0` | 采样率 0.0~1.0（`ParentBased` + `TraceIdRatioBased`） |
| `OTEL_METRICS_ENABLED` | `...metrics.enabled` | `true` | 是否采集 metrics；关闭后 meter 为 Noop |
| `OTEL_METRIC_EXPORT_INTERVAL_MS` | `...metrics.export_interval_ms` | `60000` | 指标导出间隔（毫秒，惰性节流） |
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

`kuiper/otel` 自身负责挂载 4 处：

1. `kuiper\otel\middleware\TraceWebRequest` 插入 `application.web.middleware` 最前（最外层）；
2. `kuiper\otel\middleware\TraceGuzzleRequest` 追加到 `application.http_client.default.middleware`；
3. `kuiper\otel\redis\TracingRedis` 替换 `\Redis` Bean 的连接；
4. `kuiper\otel\event\FlushTelemetryOnRequest` 追加到 `application.listeners`（请求结束自动冲刷）。

其余埋点由**被观测的包自己装配**（它们与埋点类同包，`kuiper/otel` 未安装时整段 Bean 不注册）：

- `kuiper/rpc`：`TraceRpcClient` 追加到 `application.rpc.default.middlewares`；
  `TraceRpcServer` **插入最前**到 `application.rpc.server.middleware`（代码用 `array_unshift`）；
- `kuiper/db`：`TraceDbQuery` 追加到 `application.listeners`（监听 `StatementQueriedEvent`）。

### 请求结束时自动冲刷

`Telemetry` Bean 创建时会注册 `register_shutdown_function`，
请求/进程结束时自动 flush 缓冲的 span 与剩余指标，不需要业务代码手动调用。
长驻进程（Swoole/FrankenPHP worker）在进程退出时冲刷。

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
