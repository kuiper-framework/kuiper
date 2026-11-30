<?php

declare(strict_types=1);

namespace kuiper\otel\tests;

use kuiper\otel\Telemetry;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\SDK\Metrics\MeterProviderInterface;
use OpenTelemetry\SDK\Trace\TracerProviderInterface;
use PHPUnit\Framework\TestCase;

/**
 * 常驻进程里的主动冲刷：PHP 没有常驻定时线程，
 * BatchSpanProcessor 不会自动刷新，需要显式 flush。
 */
class TelemetryFlushTest extends TestCase
{
    public function testFlushTracesWithoutProviderReturnsTrue(): void
    {
        $telemetry = new Telemetry(false, null, null, null, TraceContextPropagator::getInstance());

        $this->assertTrue($telemetry->flushTraces());
        $this->assertTrue($telemetry->flush());
    }

    public function testFlushTracesForcesTracerProviderFlush(): void
    {
        $tracerProvider = $this->createMock(TracerProviderInterface::class);
        $tracerProvider->expects($this->once())->method('forceFlush')->willReturn(true);

        $telemetry = new Telemetry(true, $tracerProvider, null, null, TraceContextPropagator::getInstance());

        $this->assertTrue($telemetry->flushTraces());
    }

    public function testFlushFlushesBothTracesAndMetrics(): void
    {
        $tracerProvider = $this->createMock(TracerProviderInterface::class);
        $tracerProvider->expects($this->once())->method('forceFlush')->willReturn(true);

        $meterProvider = $this->createMock(MeterProviderInterface::class);
        $meterProvider->expects($this->once())->method('forceFlush')->willReturn(true);

        $telemetry = new Telemetry(true, $tracerProvider, $meterProvider, null, TraceContextPropagator::getInstance());

        $this->assertTrue($telemetry->flush());
    }
}
