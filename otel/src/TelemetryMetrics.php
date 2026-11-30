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

use OpenTelemetry\API\Metrics\CounterInterface;
use OpenTelemetry\API\Metrics\HistogramInterface;

/**
 * Kuiper 埋点使用的指标集合.
 *
 * 指标名遵循 OpenTelemetry 语义约定：
 * - `http.server.request.duration` / `http.client.request.duration`（直方图，单位秒）
 * - `db.client.operation.duration`（直方图，单位秒，数据库与 Redis 共用）
 * - `http.server.requests` / `http.client.requests` / `db.client.operations`（计数器）
 *
 * 旧版语义约定的 `http.server.duration` / `http.client.duration` 已废弃，
 * 由上面的新名取代（见 https://opentelemetry.io/docs/specs/semconv/http/http-metrics/）。
 *
 * 采样指标维度时只保留低基数的属性（method、system、状态等），
 * 避免把 url.path / db.statement 这类高基数属性放进 metrics。
 */
final class TelemetryMetrics
{
    private readonly HistogramInterface $httpServerDuration;
    private readonly CounterInterface $httpServerRequests;
    private readonly HistogramInterface $httpClientDuration;
    private readonly CounterInterface $httpClientRequests;
    private readonly HistogramInterface $dbOperationDuration;
    private readonly CounterInterface $dbOperations;

    public function __construct(
        private readonly Telemetry $telemetry,
        private readonly ?MetricScheduler $metricScheduler = null,
    ) {
        $meter = $telemetry->meter('kuiper.otel');
        $this->httpServerDuration = $meter->createHistogram(
            'http.server.request.duration',
            's',
            'Duration of HTTP server requests'
        );
        $this->httpServerRequests = $meter->createCounter(
            'http.server.requests',
            '{request}',
            'Number of HTTP server requests'
        );
        $this->httpClientDuration = $meter->createHistogram(
            'http.client.request.duration',
            's',
            'Duration of outgoing HTTP requests'
        );
        $this->httpClientRequests = $meter->createCounter(
            'http.client.requests',
            '{request}',
            'Number of outgoing HTTP requests'
        );
        $this->dbOperationDuration = $meter->createHistogram(
            'db.client.operation.duration',
            's',
            'Duration of database operations, including Redis commands'
        );
        $this->dbOperations = $meter->createCounter(
            'db.client.operations',
            '{operation}',
            'Number of database operations, including Redis commands'
        );
    }

    /**
     * @param array<non-empty-string, array<mixed>|bool|float|int|string|null> $attributes
     */
    public function recordHttpServerRequest(float $durationSeconds, array $attributes): void
    {
        $this->record($this->httpServerDuration, $this->httpServerRequests, $durationSeconds, $attributes);
    }

    /**
     * @param array<non-empty-string, array<mixed>|bool|float|int|string|null> $attributes
     */
    public function recordHttpClientRequest(float $durationSeconds, array $attributes): void
    {
        $this->record($this->httpClientDuration, $this->httpClientRequests, $durationSeconds, $attributes);
    }

    /**
     * @param array<non-empty-string, array<mixed>|bool|float|int|string|null> $attributes
     */
    public function recordDbOperation(float $durationSeconds, array $attributes): void
    {
        $this->record($this->dbOperationDuration, $this->dbOperations, $durationSeconds, $attributes);
    }

    /**
     * @param array<non-empty-string, array<mixed>|bool|float|int|string|null> $attributes
     */
    private function record(
        HistogramInterface $histogram,
        CounterInterface $counter,
        float $durationSeconds,
        array $attributes,
    ): void {
        if (!$this->telemetry->isMetricsEnabled()) {
            return;
        }
        $histogram->record($durationSeconds, $attributes);
        $counter->add(1, $attributes);
        // 惰性周期导出：到达导出间隔时触发一次 collect
        $this->metricScheduler?->tick();
    }
}
