<?php

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace kuiper\otel;

use OpenTelemetry\API\Metrics\MeterInterface;
use OpenTelemetry\API\Metrics\Noop\NoopMeter;
use OpenTelemetry\API\Trace\NoopTracer;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\Context\Propagation\TextMapPropagatorInterface;
use OpenTelemetry\SDK\Logs\LoggerProviderInterface;
use OpenTelemetry\SDK\Metrics\MeterProviderInterface;
use OpenTelemetry\SDK\Trace\TracerProviderInterface;

/**
 * OTel 运行时持有者与门面.
 *
 * 一个进程一个实例（容器 Bean）。静态入口（setInstance/getInstance/isEnabled）
 * 仅用于无法注入容器的遗留调用方；框架内的中间件与 Redis 埋点均使用注入的
 * 实例（见各处的 isStarted() 判断）。静态实例是进程级可变全局，测试/常驻
 * 进程切换容器时记得重置（setInstance(null)）。
 */
final class Telemetry
{
    private static ?self $instance = null;

    /**
     * @param bool                       $enabled    总开关（traces/metrics 信号）是否开启；logs 信号独立于总开关
     * @param TextMapPropagatorInterface $propagator W3C tracecontext 传播器
     */
    public function __construct(
        private readonly bool $enabled,
        private readonly ?TracerProviderInterface $tracerProvider,
        private readonly ?MeterProviderInterface $meterProvider,
        private readonly ?MetricScheduler $metricScheduler,
        private readonly TextMapPropagatorInterface $propagator,
        private readonly bool $tracesEnabled = true,
        private readonly bool $metricsEnabled = true,
        private readonly ?LoggerProviderInterface $loggerProvider = null,
        private readonly bool $logsEnabled = false,
    ) {
    }

    /**
     * 替换静态实例；容器创建 Bean 时调用.
     */
    public static function setInstance(?self $telemetry): void
    {
        self::$instance = $telemetry;
    }

    public static function getInstance(): ?self
    {
        return self::$instance;
    }

    /**
     * 总开关（traces/metrics 信号）是否启用（读进程级静态实例）.
     *
     * logs 信号独立于总开关（isLogsEnabled()），关闭总开关只导出日志时
     * 本方法返回 false。仅供无法注入实例的遗留调用方使用；新代码请用注入
     * 实例的 isStarted().
     */
    public static function isEnabled(): bool
    {
        return null !== self::$instance && self::$instance->enabled;
    }

    public function isStarted(): bool
    {
        return $this->enabled;
    }

    public function isTracingEnabled(): bool
    {
        return $this->enabled && $this->tracesEnabled;
    }

    public function isMetricsEnabled(): bool
    {
        return $this->enabled && $this->metricsEnabled;
    }

    /**
     * logs 信号是否开启.
     *
     * logs 独立于总开关：只开 `application.otel.logs.enabled` 时也为 true
     * （此时 traces/metrics 信号关闭，见 isTracingEnabled/isMetricsEnabled）。
     */
    public function isLogsEnabled(): bool
    {
        return $this->logsEnabled;
    }

    /**
     * logs 信号的 LoggerProvider（未启用 logs 时为 null）.
     */
    public function getLoggerProvider(): ?LoggerProviderInterface
    {
        return $this->loggerProvider;
    }

    public function getMetricScheduler(): ?MetricScheduler
    {
        return $this->metricScheduler;
    }

    public function tracer(string $instrumentationScope = 'kuiper'): TracerInterface
    {
        if (!$this->isTracingEnabled() || null === $this->tracerProvider) {
            return new NoopTracer();
        }

        return $this->tracerProvider->getTracer($instrumentationScope, null, null);
    }

    public function meter(string $instrumentationScope = 'kuiper'): MeterInterface
    {
        if (!$this->isMetricsEnabled() || null === $this->meterProvider) {
            return new NoopMeter();
        }

        return $this->meterProvider->getMeter($instrumentationScope, null, null);
    }

    public function propagator(): TextMapPropagatorInterface
    {
        return $this->propagator;
    }

    /**
     * 起一个 span，返回的句柄交给 {@see endSpan()} 结束。
     *
     * 这组方法刻意不暴露 OpenTelemetry 的类型：OpenTelemetry SDK 是可选依赖
     * （未启用时相关类甚至不在 vendor 里），调用方（业务库）只拿到不透明的
     * 句柄与字符串属性，避免在没装 SDK 的环境里因类型引用而致命错误。
     *
     * 注意：框架自身的中间件与 Redis 埋点直接使用 OTel SDK API，并未走这组
     * 封装；其 docblock 声称的「可选依赖」承诺与 Telemetry 构造器里直接
     * 声明 SDK 类型相互矛盾。
     *
     * @deprecated 零生产调用方的投机性 API。保留以兼容可能的外部业务库；
     *             新代码请直接使用 OTel SDK API（或注入的 Telemetry::tracer()/meter()），
     *             待确认无外部使用者后在主版本移除。
     *
     * @param non-empty-string                               $name
     * @param array<non-empty-string, string|int|float|bool> $attributes
     * @param string|null                                    $parentTraceparent 父 trace 的 traceparent 头；给定时接续该 trace
     * @param string                                         $spanKind          producer|consumer|server|client|internal
     *
     * @return object|null span 句柄；未启用追踪时返回 null
     */
    public function startSpan(
        string $name,
        array $attributes = [],
        ?string $parentTraceparent = null,
        string $spanKind = 'internal',
        string $instrumentationScope = 'kuiper',
    ): ?object {
        if (!$this->isTracingEnabled()) {
            return null;
        }

        $builder = $this->tracer($instrumentationScope)->spanBuilder($name);
        foreach ($attributes as $key => $value) {
            $builder = $builder->setAttribute($key, $value);
        }
        $builder = $builder->setSpanKind(self::spanKind($spanKind));

        if (null !== $parentTraceparent && '' !== $parentTraceparent) {
            $builder = $builder->setParent($this->propagator()->extract(['traceparent' => $parentTraceparent]));
        }

        return $builder->startSpan();
    }

    /**
     * 结束由 {@see startSpan()} 创建的 span。
     *
     * @deprecated 与 startSpan() 同属零生产调用方的投机性 API，见其说明
     *
     * @param object|null                          $span
     * @param array<string, string|int|float|bool> $attributes
     */
    public function endSpan(?object $span, ?\Throwable $error = null, array $attributes = []): void
    {
        if (null === $span || !method_exists($span, 'end')) {
            return;
        }

        if (null !== $error && method_exists($span, 'recordException')) {
            $span->recordException($error);
            if (method_exists($span, 'setStatus')) {
                $span->setStatus(\OpenTelemetry\API\Trace\StatusCode::STATUS_ERROR, $error->getMessage());
            }
        }
        foreach ($attributes as $key => $value) {
            if (method_exists($span, 'setAttribute')) {
                $span->setAttribute($key, $value);
            }
        }
        $span->end();
    }

    /**
     * 记录一个计数指标。
     *
     * @deprecated 零生产调用方的投机性 API，见 startSpan() 说明；
     *             框架内指标记录走 TelemetryMetrics 的预建仪表
     *
     * @param array<non-empty-string, string|int|float|bool> $attributes
     */
    public function recordCounter(
        string $name,
        array $attributes = [],
        int $value = 1,
        string $unit = '{item}',
        string $description = '',
        string $instrumentationScope = 'kuiper',
    ): void {
        if (!$this->isMetricsEnabled()) {
            return;
        }
        $this->meter($instrumentationScope)->createCounter($name, $unit, $description)->add($value, $attributes);
    }

    /**
     * 记录一个直方图指标（如处理耗时）。
     *
     * @deprecated 零生产调用方的投机性 API，见 startSpan() 说明；
     *             框架内指标记录走 TelemetryMetrics 的预建仪表
     *
     * @param array<non-empty-string, string|int|float|bool> $attributes
     */
    public function recordHistogram(
        string $name,
        float $value,
        array $attributes = [],
        string $unit = 's',
        string $description = '',
        string $instrumentationScope = 'kuiper',
    ): void {
        if (!$this->isMetricsEnabled()) {
            return;
        }
        $this->meter($instrumentationScope)->createHistogram($name, $unit, $description)->record($value, $attributes);
    }

    /**
     * 当前上下文的 traceparent 头（无活动 span 时返回 null）。
     *
     * @deprecated 零生产调用方的投机性 API，见 startSpan() 说明；
     *             需要当前 traceparent 时可直接用 injectIntoCarrier()
     */
    public function currentTraceparent(): ?string
    {
        return $this->injectIntoCarrier()['traceparent'] ?? null;
    }

    /**
     * @return 0|1|2|3|4 OTel 的 SpanKind 取值
     *
     * @throws OtelException 未知取值（拼写错误无法静默落回 internal）
     */
    private static function spanKind(string $kind): int
    {
        return match (strtolower($kind)) {
            'producer' => SpanKind::KIND_PRODUCER,
            'consumer' => SpanKind::KIND_CONSUMER,
            'server' => SpanKind::KIND_SERVER,
            'client' => SpanKind::KIND_CLIENT,
            'internal' => SpanKind::KIND_INTERNAL,
            default => throw new OtelException(sprintf('Unknown span kind "%s", expected producer|consumer|server|client|internal', $kind)),
        };
    }

    /**
     * 把当前上下文的 trace 传播头（traceparent 等）注入数组载体，
     * 供写入 PSR-7 请求头或 RPC 请求属性.
     *
     * @return array<string, string>
     */
    public function injectIntoCarrier(): array
    {
        $carrier = [];
        $this->propagator->inject($carrier);

        return self::stringifyCarrier($carrier);
    }

    /**
     * @param mixed $carrier 传播器可能写入任意类型的载体，这里显式收窄
     *
     * @return array<string, string>
     */
    private static function stringifyCarrier(mixed $carrier): array
    {
        $headers = [];
        if (is_array($carrier)) {
            foreach ($carrier as $name => $value) {
                if (is_string($name) && is_string($value)) {
                    $headers[$name] = $value;
                }
            }
        }

        return $headers;
    }

    /**
     * 立即触发一次指标导出.
     */
    public function flushMetrics(): bool
    {
        if (null !== $this->metricScheduler) {
            return $this->metricScheduler->flush();
        }
        // 没有调度器但有 MeterProvider（例如手动构造 Telemetry）时，直接冲刷 Provider
        if (null !== $this->meterProvider) {
            try {
                return $this->meterProvider->forceFlush();
            } catch (\Throwable) {
                return false;
            }
        }

        return true;
    }

    /**
     * 立即冲刷并导出缓冲的 span.
     *
     * PHP 没有常驻定时线程，BatchSpanProcessor 的定时刷新不会自动触发，
     * 常驻进程（Swoole / FrankenPHP）里需要显式冲刷才能把 span 发出去。
     */
    public function flushTraces(): bool
    {
        if (null === $this->tracerProvider) {
            return true;
        }

        try {
            return $this->tracerProvider->forceFlush();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 冲刷缓冲的 logs（批量处理器队列里的 LogRecord）.
     */
    public function flushLogs(): bool
    {
        if (null === $this->loggerProvider) {
            return true;
        }

        try {
            return $this->loggerProvider->forceFlush();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 冲刷 span、指标与日志（用于常驻进程中的一次请求结束后立即上报）.
     */
    public function flush(): bool
    {
        return $this->flushTraces() && $this->flushMetrics() && $this->flushLogs();
    }

    /**
     * 强制冲刷 trace/logs 并导出剩余指标，之后 Provider 不再可用.
     */
    public function shutdown(): bool
    {
        $success = true;
        if (null !== $this->metricScheduler && !$this->metricScheduler->shutdown()) {
            $success = false;
        }
        if (null !== $this->tracerProvider && !$this->tracerProvider->shutdown()) {
            $success = false;
        }
        if (null !== $this->meterProvider && !$this->meterProvider->shutdown()) {
            $success = false;
        }
        if (null !== $this->loggerProvider && !$this->loggerProvider->shutdown()) {
            $success = false;
        }

        return $success;
    }
}
