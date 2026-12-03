# Kuiper Otel

基于 [OpenTelemetry PHP SDK](https://opentelemetry.io/docs/languages/php/) 的可观测性组件：分布式追踪（trace）与指标（metrics）采集，经 OTLP/HTTP(protobuf) 推送到 Collector。内置 HTTP 入站/出站、数据库、Redis、RPC 等埋点，`OTEL_ENABLED=false`（默认）时零开销。

## 安装

```bash
composer require kuiper/otel
```

## 使用示例

在应用配置类列表中注册 `OtelConfiguration`，再用环境变量启用：

```php
use kuiper\otel\OtelConfiguration;

return [
    'configuration' => [
        OtelConfiguration::class,
        // ... 其余配置类
    ],
];
```

```bash
export OTEL_ENABLED=true
export OTEL_SERVICE_NAME=ip-server
export OTEL_EXPORTER_OTLP_ENDPOINT=http://127.0.0.1:4318
```

即可看到 HTTP 入站、数据库、Redis、HTTP 出站的 trace 与 metrics。业务代码也可通过容器中的 `Telemetry` 门面获取 `tracer()` / `meter()`。

## 文档

[可观测性模块](https://kuiper-framework.github.io/modules/otel/)
