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

namespace kuiper\otel\tests;

use kuiper\otel\MetricScheduler;
use kuiper\otel\OtelException;
use kuiper\otel\Telemetry;
use OpenTelemetry\API\Metrics\Noop\NoopMeter;
use OpenTelemetry\API\Trace\NoopTracer;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Metrics\MeterProvider;
use OpenTelemetry\SDK\Metrics\MeterProviderInterface;
use OpenTelemetry\SDK\Metrics\MetricExporter\InMemoryExporter as InMemoryMetricExporter;
use OpenTelemetry\SDK\Metrics\MetricReader\ExportingReader;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use OpenTelemetry\SDK\Trace\TracerProviderInterface;
use PHPUnit\Framework\TestCase;

/**
 * Telemetry 门面的 span / 指标 / 上下文传播行为.
 *
 * 全部使用内存 exporter，不产生任何网络请求。
 */
class TelemetryTest extends TestCase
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

    public function testIsEnabledFollowsTheStaticInstance(): void
    {
        $this->assertTrue(Telemetry::isEnabled());
        $this->assertTrue($this->telemetry->isStarted());
        $this->assertTrue($this->telemetry->isTracingEnabled());
        $this->assertTrue($this->telemetry->isMetricsEnabled());

        Telemetry::setInstance(null);
        $this->assertFalse(Telemetry::isEnabled());
    }

    public function testStartSpanReturnsNullWhenTracingIsDisabled(): void
    {
        $telemetry = new Telemetry(true, null, null, null, TraceContextPropagator::getInstance(), false);

        $this->assertNull($telemetry->startSpan('noop'));
        $this->assertFalse($telemetry->isTracingEnabled());
    }

    public function testStartSpanRecordsSpanWithAttributes(): void
    {
        $span = $this->telemetry->startSpan('unit.span', ['k' => 'v', 'n' => 3]);

        $this->assertNotNull($span);
        $this->telemetry->endSpan($span);

        $spans = $this->spanStorage->getSpans();
        $this->assertCount(1, $spans);
        $this->assertSame('unit.span', $spans[0]->getName());
        $attributes = $spans[0]->getAttributes()->toArray();
        $this->assertSame('v', $attributes['k']);
        $this->assertSame(3, $attributes['n']);
    }

    public function testStartSpanMapsSpanKind(): void
    {
        // 原用例包含 'unknown-kind' => KIND_INTERNAL，固化了「未知取值静默
        // 落回 internal」的缺陷；现在未知取值抛 OtelException（见下一个用例）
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
        $this->telemetry->startSpan('span-bad', [], null, 'consummer');
    }

    public function testStartSpanContinuesTheParentTrace(): void
    {
        $traceId = '11111111111111111111111111111111';
        $parentSpanId = '2222222222222222';

        $span = $this->telemetry->startSpan(
            'child',
            [],
            sprintf('00-%s-%s-01', $traceId, $parentSpanId)
        );
        $this->assertNotNull($span);
        $this->telemetry->endSpan($span);

        $spans = $this->spanStorage->getSpans();
        $this->assertCount(1, $spans);
        $this->assertSame($traceId, $spans[0]->getTraceId());
    }

    public function testEndSpanRecordsExceptionAndMarksErrorStatus(): void
    {
        $span = $this->telemetry->startSpan('failing');
        $this->assertNotNull($span);

        $this->telemetry->endSpan($span, new \RuntimeException('boom'));

        $spans = $this->spanStorage->getSpans();
        $this->assertCount(1, $spans);
        $this->assertSame(StatusCode::STATUS_ERROR, $spans[0]->getStatus()->getCode());
        $this->assertSame('boom', $spans[0]->getStatus()->getDescription());
        $this->assertCount(1, $spans[0]->getEvents());
    }

    public function testEndSpanAppliesExtraAttributes(): void
    {
        $span = $this->telemetry->startSpan('span');
        $this->assertNotNull($span);

        $this->telemetry->endSpan($span, null, ['http.status_code' => 500]);

        $spans = $this->spanStorage->getSpans();
        $this->assertSame(500, $spans[0]->getAttributes()->toArray()['http.status_code']);
    }

    public function testEndSpanIgnoresNullSpan(): void
    {
        $this->telemetry->endSpan(null);

        $this->assertEmpty($this->spanStorage->getSpans());
    }

    public function testRecordCounterIsExported(): void
    {
        $this->telemetry->recordCounter('unit.counter', ['k' => 'v'], 3, '{item}', 'a counter');

        $this->metricReader->collect();
        $collected = $this->metricExporter->collect();

        $names = [];
        foreach ($collected as $metric) {
            $names[] = $metric->name;
        }
        $this->assertContains('unit.counter', $names);
    }

    public function testRecordHistogramIsExported(): void
    {
        $this->telemetry->recordHistogram('unit.histogram', 1.5, ['k' => 'v']);

        $this->metricReader->collect();
        $collected = $this->metricExporter->collect();

        $names = [];
        foreach ($collected as $metric) {
            $names[] = $metric->name;
        }
        $this->assertContains('unit.histogram', $names);
    }

    public function testRecordCounterIsIgnoredWhenMetricsAreDisabled(): void
    {
        $telemetry = new Telemetry(true, null, null, null, TraceContextPropagator::getInstance(), true, false);

        $telemetry->recordCounter('ignored.counter', [], 1);
        $telemetry->recordHistogram('ignored.histogram', 1.0);

        $this->metricReader->collect();
        $this->assertCount(0, $this->metricExporter->collect());
    }

    public function testTracerIsNoopWhenTracingIsDisabled(): void
    {
        $telemetry = new Telemetry(true, null, null, null, TraceContextPropagator::getInstance(), false);

        $this->assertInstanceOf(NoopTracer::class, $telemetry->tracer());
    }

    public function testMeterIsNoopWhenMetricsAreDisabled(): void
    {
        $telemetry = new Telemetry(true, null, null, null, TraceContextPropagator::getInstance(), true, false);

        $this->assertInstanceOf(NoopMeter::class, $telemetry->meter());
    }

    public function testCurrentTraceparentIsNullWithoutActiveSpan(): void
    {
        $this->assertNull($this->telemetry->currentTraceparent());
        $this->assertSame([], $this->telemetry->injectIntoCarrier());
    }

    public function testInjectIntoCarrierContainsTraceparentInsideActiveSpan(): void
    {
        $span = $this->telemetry->startSpan('carrier');
        $this->assertNotNull($span);
        $scope = $span->activate();

        try {
            $carrier = $this->telemetry->injectIntoCarrier();
            $this->assertArrayHasKey('traceparent', $carrier);
            $this->assertMatchesRegularExpression(
                '/^00-[0-9a-f]{32}-[0-9a-f]{16}-[0-9a-f]{2}$/',
                $carrier['traceparent']
            );
            $this->assertSame($carrier['traceparent'], $this->telemetry->currentTraceparent());
        } finally {
            $scope->detach();
        }
    }

    public function testPropagatorIsExposed(): void
    {
        $this->assertInstanceOf(TraceContextPropagator::class, $this->telemetry->propagator());
    }

    public function testFlushWithoutProvidersSucceeds(): void
    {
        $telemetry = new Telemetry(false, null, null, null, TraceContextPropagator::getInstance());

        $this->assertTrue($telemetry->flushTraces());
        $this->assertTrue($telemetry->flushMetrics());
        $this->assertTrue($telemetry->flush());
        $this->assertTrue($telemetry->shutdown());
    }

    public function testFlushForcesTracerProviderFlush(): void
    {
        $tracerProvider = $this->createMock(TracerProviderInterface::class);
        $tracerProvider->expects($this->once())->method('forceFlush')->willReturn(true);

        $telemetry = new Telemetry(true, $tracerProvider, null, null, TraceContextPropagator::getInstance());

        $this->assertTrue($telemetry->flushTraces());
    }

    public function testFlushUsesTheMetricSchedulerWhenPresent(): void
    {
        $meterProvider = $this->createMock(MeterProviderInterface::class);
        $meterProvider->expects($this->never())->method('forceFlush');

        $telemetry = new Telemetry(
            true,
            null,
            $meterProvider,
            new MetricScheduler($this->metricReader, 60000),
            TraceContextPropagator::getInstance()
        );

        $this->assertTrue($telemetry->flushMetrics());
    }

    public function testFlushFallsBackToMeterProviderWhenNoSchedulerExists(): void
    {
        $meterProvider = $this->createMock(MeterProviderInterface::class);
        $meterProvider->expects($this->once())->method('forceFlush')->willReturn(true);

        $telemetry = new Telemetry(true, null, $meterProvider, null, TraceContextPropagator::getInstance());

        $this->assertTrue($telemetry->flushMetrics());
    }

    public function testMetricSchedulerIsExposed(): void
    {
        $this->assertInstanceOf(MetricScheduler::class, $this->telemetry->getMetricScheduler());
    }

    public function testShutdownPropagatesProviderFailures(): void
    {
        $tracerProvider = $this->createMock(TracerProviderInterface::class);
        $tracerProvider->expects($this->once())->method('shutdown')->willReturn(false);

        $telemetry = new Telemetry(true, $tracerProvider, null, null, TraceContextPropagator::getInstance());

        $this->assertFalse($telemetry->shutdown());
    }
}
