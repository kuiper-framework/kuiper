<?php

declare(strict_types=1);

namespace kuiper\otel\tests;

use kuiper\otel\Telemetry;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\SDK\Logs\LoggerProviderInterface;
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

    public function testFlushLogsWithoutProviderReturnsTrue(): void
    {
        $telemetry = new Telemetry(true, null, null, null, TraceContextPropagator::getInstance());

        $this->assertTrue($telemetry->flushLogs());
    }

    public function testFlushIncludesLogs(): void
    {
        $loggerProvider = $this->createMock(LoggerProviderInterface::class);
        // flushLogs() 与 flush() 各冲刷一次
        $loggerProvider->expects($this->exactly(2))->method('forceFlush')->willReturn(true);

        $telemetry = new Telemetry(
            true,
            null,
            null,
            null,
            TraceContextPropagator::getInstance(),
            true,
            true,
            $loggerProvider,
            true
        );

        $this->assertTrue($telemetry->flushLogs());
        $this->assertTrue($telemetry->flush());
    }

    /**
     * 导出通道异常不能把异常抛给调用方（冲刷失败只影响可观测性）.
     */
    public function testFlushLogsSwallowsExporterErrors(): void
    {
        $loggerProvider = $this->createMock(LoggerProviderInterface::class);
        $loggerProvider->method('forceFlush')->willThrowException(new \RuntimeException('collector is down'));

        $telemetry = new Telemetry(
            true,
            null,
            null,
            null,
            TraceContextPropagator::getInstance(),
            true,
            true,
            $loggerProvider,
            true
        );

        $this->assertFalse($telemetry->flushLogs());
    }

    public function testShutdownClosesLoggerProvider(): void
    {
        $loggerProvider = $this->createMock(LoggerProviderInterface::class);
        $loggerProvider->expects($this->once())->method('shutdown')->willReturn(true);

        $telemetry = new Telemetry(
            true,
            null,
            null,
            null,
            TraceContextPropagator::getInstance(),
            true,
            true,
            $loggerProvider,
            true
        );

        $this->assertTrue($telemetry->shutdown());
    }

    public function testLogsEnabledFollowsTheFlag(): void
    {
        $enabled = new Telemetry(
            true,
            null,
            null,
            null,
            TraceContextPropagator::getInstance(),
            true,
            true,
            null,
            true
        );
        $disabled = new Telemetry(
            true,
            null,
            null,
            null,
            TraceContextPropagator::getInstance(),
            true,
            true,
            null,
            false
        );

        $this->assertTrue($enabled->isLogsEnabled());
        $this->assertFalse($disabled->isLogsEnabled());
    }
}
