# OTel 测试

## 测试思路

OTel 埋点代码的单元测试要回答两个问题：**span 有没有被创建、内容对不对**，以及
**配置解析是否正确**。两者都不需要真实的 OTel Collector：

- 用 OpenTelemetry SDK 自带的 **内存 exporter**（`InMemoryExporter` /
  `InMemoryMetricExporter`）收集数据，配合 `SimpleSpanProcessor` 同步落内存，
  断言立即可见，全程零网络请求；
- 配置解析直接测 `TelemetryOptions::fromConfig()`——它是纯值对象，构造时完成
  全部校验；
- `Telemetry` 持有进程级静态实例（`Telemetry::setInstance()`），测试结束必须
  还原，避免污染其它用例。

框架自身对以上三块都有完整覆盖（`otel/tests/`）：`TelemetryTest`、
`TelemetryOptionsTest`、`TelemetryMetricsTest` 等，业务项目可直接照搬这套写法。

## 构造一个只进内存的 Telemetry

`Telemetry` 构造函数接受 Provider 与传播器，测试里全部换成内存实现：

```php
<?php

declare(strict_types=1);

namespace App\Tests\Otel;

use kuiper\otel\MetricScheduler;
use kuiper\otel\Telemetry;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\SDK\Metrics\MeterProvider;
use OpenTelemetry\SDK\Metrics\MetricExporter\InMemoryExporter as InMemoryMetricExporter;
use OpenTelemetry\SDK\Metrics\MetricReader\ExportingReader;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;

class TelemetryTest extends TestCase
{
    private InMemoryExporter $spanStorage;
    private InMemoryMetricExporter $metricExporter;
    private ExportingReader $metricReader;
    private Telemetry $telemetry;

    protected function setUp(): void
    {
        // trace：SimpleSpanProcessor 同步把结束的 span 写进内存 exporter
        $this->spanStorage = new InMemoryExporter();
        $tracerProvider = TracerProvider::builder()
            ->addSpanProcessor(new SimpleSpanProcessor($this->spanStorage))
            ->build();

        // metrics：ExportingReader 收集后写入内存 exporter
        $this->metricExporter = new InMemoryMetricExporter();
        $this->metricReader = new ExportingReader($this->metricExporter);
        $meterProvider = MeterProvider::builder()
            ->addReader($this->metricReader)
            ->build();

        $this->telemetry = new Telemetry(
            true,
            $tracerProvider,
            $meterProvider,
            new MetricScheduler($this->metricReader, 60000),
            TraceContextPropagator::getInstance()
        );
        // 业务代码可能读静态入口，测试里同步替换
        Telemetry::setInstance($this->telemetry);
    }

    protected function tearDown(): void
    {
        // 静态实例是进程级全局，必须还原，否则污染其它用例
        Telemetry::setInstance(null);
    }
}
```

::: warning 静态实例必须还原
`Telemetry::setInstance()` 写的是进程级静态属性。不在 `tearDown()` 里
`setInstance(null)`，其它不碰 OTel 的用例可能读到残留实例而行为异常。
:::

::: tip 两个容易踩的测试细节
- **`MeterProvider` 不加 reader 也能构建成功**：`MeterProvider::builder()->build()`
  在没有挂任何 reader 时不报错，指标写入被**静默丢弃**。想断言「metrics 启用
  但不导出」的行为，正好可以用这种构造；要断言指标内容，必须挂
  `ExportingReader`（见上）。
- **W3C `traceparent` 的 flags 位实测输出 `03`**（采样位 `01` + 随机位 `02`），
  不是最小的 `01`。写断言时别用 `/^00-.*-01$/` 这类正则，否则会误报。
:::

## 断言 span 名称、属性与错误状态

`startSpan()` / `endSpan()` 是 `Telemetry` 的门面方法（返回不透明句柄，
避免业务库直接依赖 OTel 类型）。结束的 span 已经同步写入 `InMemoryExporter`，
直接断言：

```php
use OpenTelemetry\API\Trace\StatusCode;

public function testStartSpanRecordsSpanWithAttributes(): void
{
    $span = $this->telemetry->startSpan('order.create', ['order.id' => 42]);
    $this->assertNotNull($span);
    $this->telemetry->endSpan($span, new \RuntimeException('boom'));

    $spans = $this->spanStorage->getSpans();
    $this->assertCount(1, $spans);

    $recorded = $spans[0];
    $this->assertSame('order.create', $recorded->getName());
    $this->assertSame(42, $recorded->getAttributes()->toArray()['order.id']);

    // 传入异常时：记录异常事件 + 标记 Error 状态
    $this->assertSame(StatusCode::STATUS_ERROR, $recorded->getStatus()->getCode());
    $this->assertSame('boom', $recorded->getStatus()->getDescription());
    $this->assertCount(1, $recorded->getEvents());
}
```

追踪父 trace 时，给 `startSpan()` 传上游的 `traceparent` 头，断言
`getTraceId()` 与之一致：

```php
public function testStartSpanContinuesTheParentTrace(): void
{
    $traceId = '11111111111111111111111111111111';
    $span = $this->telemetry->startSpan(
        'child',
        [],
        sprintf('00-%s-2222222222222222-01', $traceId)
    );

    $this->assertNotNull($span);
    $this->telemetry->endSpan($span);

    $this->assertSame($traceId, $this->spanStorage->getSpans()[0]->getTraceId());
}
```

## 断言 spanKind

`startSpan()` 的第 4 个参数是字符串形式的 spanKind（`internal` 为默认值），
内部映射到 `OpenTelemetry\API\Trace\SpanKind` 常量。未知取值**不静默落回
internal**，而是抛 `OtelException`：

```php
use kuiper\otel\OtelException;
use OpenTelemetry\API\Trace\SpanKind;

public function testStartSpanMapsSpanKind(): void
{
    $cases = [
        'client' => SpanKind::KIND_CLIENT,
        'server' => SpanKind::KIND_SERVER,
        'producer' => SpanKind::KIND_PRODUCER,
        'consumer' => SpanKind::KIND_CONSUMER,
        'internal' => SpanKind::KIND_INTERNAL,
    ];

    foreach ($cases as $name => $expected) {
        $span = $this->telemetry->startSpan('span-'.$name, [], null, $name);
        $this->assertNotNull($span);
        $this->telemetry->endSpan($span);
    }

    $spans = $this->spanStorage->getSpans();
    $this->assertCount(count($cases), $spans);
    foreach (array_values($cases) as $index => $expected) {
        $this->assertSame($expected, $spans[$index]->getKind());
    }
}

public function testStartSpanRejectsUnknownSpanKind(): void
{
    $this->expectException(OtelException::class);
    $this->expectExceptionMessage('Unknown span kind');
    // 拼写错误（如 'consummer'）必须显式失败，而不是静默生成 INTERNAL span
    $this->telemetry->startSpan('span-bad', [], null, 'consummer');
}
```

框架自己的埋点（`TraceWebRequest` / `TraceGuzzleRequest` / `RedisTracer` /
RPC 中间件）不走 `startSpan()`，而是直接用 SDK API `setSpanKind(...)`。
测试它们时同样从 `InMemoryExporter` 取 span 断言 `getName()` 与 `getKind()`，
例如 HTTP 入站埋点的 span 名是 `GET /api/users/{id}`（数字段归一化为
`{id}`）、kind 为 `SpanKind::KIND_SERVER`（见 `otel/tests/TraceWebRequestTest.php`）。

::: tip startSpan 已标记 @deprecated
`startSpan()` / `endSpan()` / `recordCounter()` / `recordHistogram()` 在源码中
标记为 `@deprecated`（面向外部业务库的兼容门面）。新代码推荐直接使用注入的
`Telemetry::tracer()` / `meter()` 返回的 SDK 对象；断言方式不变——span 结束后
从 `InMemoryExporter::getSpans()` 读取。
:::

## 断言指标导出

指标经 `ExportingReader` 收集后再由内存 exporter 暴露。`collect()` 两次：
先让 reader 收集，再从 exporter 读取快照：

```php
use kuiper\otel\TelemetryMetrics;

public function testRecordedMetricsAreExported(): void
{
    $metrics = new TelemetryMetrics($this->telemetry, $this->telemetry->getMetricScheduler());

    $metrics->recordDbOperation(0.123, [
        'db.system.name' => 'mysql',
        'db.operation.name' => 'SELECT',
    ]);
    $metrics->recordHttpServerRequest(0.5, [
        'http.request.method' => 'GET',
        'http.response.status_code' => 200,
    ]);

    $this->metricReader->collect();
    $collected = $this->metricExporter->collect();

    $names = [];
    foreach ($collected as $metric) {
        $names[] = $metric->name;
    }
    $this->assertContains('db.client.operation.duration', $names);
    $this->assertContains('http.server.request.duration', $names);
}
```

`TelemetryMetrics` 记录的 6 个指标名与维度见
[概述 · 指标清单](/modules/otel/#指标清单)。

## 禁用路径：零开销与 Noop

`Telemetry` 的第 1 个参数是总开关，第 6/7 个参数分别控制 trace / metrics。
关闭时 `tracer()` / `meter()` 返回 Noop 实现，门面方法全部短路——这正是
「关闭即零开销」的行为契约，值得用测试锁定：

```php
use OpenTelemetry\API\Metrics\Noop\NoopMeter;
use OpenTelemetry\API\Trace\NoopTracer;

public function testDisabledTelemetryIsNoop(): void
{
    $telemetry = new Telemetry(false, null, null, null, TraceContextPropagator::getInstance());

    $this->assertFalse($telemetry->isStarted());
    $this->assertNull($telemetry->startSpan('never'));          // 直接返回 null
    $this->assertInstanceOf(NoopTracer::class, $telemetry->tracer());
    $this->assertInstanceOf(NoopMeter::class, $telemetry->meter());
    $this->assertSame([], $telemetry->injectIntoCarrier());      // 无活动上下文
}

public function testTracingCanBeDisabledIndependently(): void
{
    // enabled=true 但 tracesEnabled=false：只关 trace，不影响 metrics
    $telemetry = new Telemetry(true, null, null, null, TraceContextPropagator::getInstance(), false);

    $this->assertNull($telemetry->startSpan('noop'));
    $this->assertFalse($telemetry->isTracingEnabled());
    $this->assertTrue($telemetry->isMetricsEnabled());
}
```

## 测试 TelemetryOptions 配置解析

`TelemetryOptions::fromConfig()` 接收 `application.otel` 配置节数组，构造时
完成全部校验。测试覆盖三类场景：默认值、非法配置抛 `OtelException`、
环境变量风格的宽松字面量：

```php
use kuiper\otel\OtelException;
use kuiper\otel\TelemetryOptions;

public function testDefaultsAreDisabled(): void
{
    $options = TelemetryOptions::fromConfig([]);

    $this->assertFalse($options->isEnabled());
    $this->assertSame('http://127.0.0.1:4318', $options->getEndpoint());
    $this->assertSame(TelemetryOptions::PROTOCOL_HTTP_PROTOBUF, $options->getProtocol());
    $this->assertTrue($options->isTracesEnabled());
    $this->assertSame(1.0, $options->getSamplerArg());
}

public function testEnabledWithoutServiceNameThrows(): void
{
    $this->expectException(OtelException::class);
    $this->expectExceptionMessage('service_name');
    TelemetryOptions::fromConfig(['enabled' => true]);
}

public function testInvalidEndpointThrows(): void
{
    $this->expectException(OtelException::class);
    $this->expectExceptionMessage('endpoint');
    TelemetryOptions::fromConfig([
        'enabled' => true,
        'service_name' => 'app',
        'exporter' => ['endpoint' => 'not a url'],
    ]);
}

public function testParsesEnvStyleValues(): void
{
    // 与环境变量注入后的取值一致：字符串布尔、字符串数字、逗号分隔 headers
    $options = TelemetryOptions::fromConfig([
        'enabled' => 'true',
        'service_name' => ' demo ',
        'exporter' => [
            'endpoint' => 'http://collector:4318',
            'headers' => 'authorization=Bearer token, x-team=kuiper',
            'timeout' => '5000',
        ],
        'traces' => ['sampler_arg' => '0.25'],
        'metrics' => ['enabled' => 'false'],
        'instrumentation' => ['db' => 'false', 'http_client' => '1'],
    ]);

    $this->assertSame('demo', $options->getServiceName());
    $this->assertSame(['authorization' => 'Bearer token', 'x-team' => 'kuiper'], $options->getHeaders());
    $this->assertSame(5000, $options->getTimeoutMs());
    $this->assertSame(0.25, $options->getSamplerArg());
    $this->assertFalse($options->isMetricsEnabled());
    $this->assertFalse($options->isDbEnabled());
    $this->assertTrue($options->isHttpClientEnabled());
}
```

非法值校验同样值得锁定：`sampler_arg` 越界、`export_interval_ms <= 0`、
布尔字面量拼错（`'ture'`）都会抛 `OtelException`，而不是静默回落默认值
（见 `otel/tests/TelemetryOptionsParsingTest.php`）。

## 测试自动挂载（OtelConfiguration）

`OtelConfiguration::getDefinitions()` 在容器构建期把中间件 / 监听器写回
`application.*` 配置。测试时构造 `Config`、`setConfig()` 后调用
`getDefinitions()`，断言挂载结果——不会创建任何 Provider：

```php
use kuiper\helper\Config;
use kuiper\otel\OtelConfiguration;
use kuiper\otel\middleware\TraceGuzzleRequest;
use kuiper\otel\middleware\TraceWebRequest;

public function testEnabledMountsInstrumentation(): void
{
    $_ENV['OTEL_ENABLED'] = 'true';
    $_ENV['OTEL_SERVICE_NAME'] = 'demo';

    $config = Config::create();
    $configuration = new OtelConfiguration();
    $configuration->setConfig($config);
    $configuration->getDefinitions();

    // 入站埋点插到最前（最外层），出站埋点追加到默认客户端
    $this->assertSame([TraceWebRequest::class], $config->get('application.web.middleware'));
    $this->assertSame([TraceGuzzleRequest::class], $config->get('application.http_client.default.middleware'));
    $this->assertContains(
        \kuiper\otel\event\FlushTelemetryOnRequest::class,
        $config->get('application.listeners')
    );
}
```

::: warning 隔离环境变量
`env()` 依次读 `$_ENV`、`$_SERVER`、`getenv()`，三者都是进程级全局。
参照 `otel/tests/OtelConfigurationTest.php` 的做法：`setUp()` 里备份并
清除相关变量，`tearDown()` 里恢复，避免用例间串扰。
:::

## 避免真实上报的要点

- **不要在单测里用 `ProviderFactory` / `OtlpExporterFactory`**——它们构建的
  是真实 OTLP 导出通道。单测直接注入内存 exporter 组装的 Provider。
- **手动 `new Telemetry(...)` 不注册 shutdown 冲刷**。容器里的 `Telemetry`
  Bean（`OtelConfiguration::telemetry()`）才注册 `register_shutdown_function`，
  测试构造的实例不会在进程退出时触网。
- 需要验证冲刷行为时，mock Provider 接口即可：

```php
use OpenTelemetry\SDK\Metrics\MeterProviderInterface;
use OpenTelemetry\SDK\Trace\TracerProviderInterface;

public function testFlushForcesBothProviders(): void
{
    $tracerProvider = $this->createMock(TracerProviderInterface::class);
    $tracerProvider->expects($this->once())->method('forceFlush')->willReturn(true);
    $meterProvider = $this->createMock(MeterProviderInterface::class);
    $meterProvider->expects($this->once())->method('forceFlush')->willReturn(true);

    $telemetry = new Telemetry(true, $tracerProvider, $meterProvider, null, TraceContextPropagator::getInstance());

    $this->assertTrue($telemetry->flush());
}
```

## 测试清单

- 开关三态：全关（Noop）、只关 trace、只关 metrics
- span 名称、属性、kind、父 trace 接续、错误状态与异常事件
- 未知 spanKind 抛 `OtelException`
- 指标名与维度落库（内存 exporter 断言）
- `TelemetryOptions` 默认值 / 非法配置 / 宽松字面量解析
- `OtelConfiguration` 挂载位置（入站最前、出站追加、监听器追加）与幂等
- 静态实例 `setInstance(null)` 还原

## 下一步

- [配置指南](./configuration)：环境变量与 `application.otel` 配置节
- [概述](/modules/otel/)：埋点覆盖与 span 命名约定（断言 span 名称时的参照）
