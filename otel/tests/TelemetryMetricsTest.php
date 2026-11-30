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

namespace kuiper\otel\test;

use kuiper\otel\MetricScheduler;
use kuiper\otel\Telemetry;
use kuiper\otel\TelemetryMetrics;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\SDK\Metrics\MeterProvider;
use OpenTelemetry\SDK\Metrics\MetricExporter\InMemoryExporter as InMemoryMetricExporter;
use OpenTelemetry\SDK\Metrics\MetricReader\ExportingReader;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;

class TelemetryMetricsTest extends TestCase
{
    private InMemoryExporter $spanStorage;
    private InMemoryMetricExporter $metricExporter;
    private ExportingReader $metricReader;
    private Telemetry $telemetry;

    protected function setUp(): void
    {
        $this->spanStorage = new InMemoryExporter();
        $tracerProvider = TracerProvider::builder()
            ->addSpanProcessor(new SimpleSpanProcessor($this->spanStorage))
            ->build();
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
        Telemetry::setInstance($this->telemetry);
    }

    protected function tearDown(): void
    {
        Telemetry::setInstance(null);
    }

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
        $metrics->recordHttpClientRequest(0.2, [
            'http.request.method' => 'GET',
        ]);

        $this->metricReader->collect();
        $collected = $this->metricExporter->collect();
        $names = [];
        foreach ($collected as $metric) {
            $names[] = $metric->name;
        }

        $this->assertContains('db.client.operation.duration', $names);
        $this->assertContains('db.client.operations', $names);
        $this->assertContains('http.server.request.duration', $names);
        $this->assertContains('http.server.requests', $names);
        $this->assertContains('http.client.request.duration', $names);
        $this->assertContains('http.client.requests', $names);
    }

    public function testDisabledTelemetryRecordsNothing(): void
    {
        $disabled = new Telemetry(false, null, null, null, TraceContextPropagator::getInstance());
        Telemetry::setInstance($disabled);
        $metrics = new TelemetryMetrics($disabled);

        // 禁用时不抛异常、不产生数据
        $metrics->recordDbOperation(0.1, ['db.system.name' => 'mysql']);
        $metrics->recordHttpServerRequest(0.1, []);

        $this->assertFalse($disabled->isStarted());
        $this->assertFalse(Telemetry::isEnabled());
        $this->assertEmpty($this->spanStorage->getSpans());
    }
}
