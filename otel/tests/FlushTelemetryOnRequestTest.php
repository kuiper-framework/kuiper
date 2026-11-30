<?php

declare(strict_types=1);

namespace kuiper\otel\tests;

use kuiper\otel\event\FlushTelemetryOnRequest;
use kuiper\otel\Telemetry;
use kuiper\runtime\event\TelemetryFlushable;
use kuiper\runtime\event\RequestFinished;
use kuiper\runtime\event\RequestStarted;
use Nyholm\Psr7\Factory\Psr17Factory;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\SDK\Metrics\MeterProviderInterface;
use OpenTelemetry\SDK\Trace\TracerProviderInterface;
use PHPUnit\Framework\TestCase;

/**
 * 请求结束事件触发 OTel 冲刷.
 */
class FlushTelemetryOnRequestTest extends TestCase
{
    public function testSubscribesFlushableMarker(): void
    {
        $listener = new FlushTelemetryOnRequest($this->createTelemetry());

        // 订阅标记接口: 实现该接口的事件(请求结束、消息处理完成等)都会触发冲刷
        $this->assertSame([TelemetryFlushable::class], $listener->getSubscribedEvents());
    }

    public function testFlushesOnCustomFlushableEvent(): void
    {
        $meterProvider = $this->createMock(MeterProviderInterface::class);
        $meterProvider->expects($this->once())->method('forceFlush')->willReturn(true);

        $tracerProvider = $this->createMock(TracerProviderInterface::class);
        $tracerProvider->expects($this->once())->method('forceFlush')->willReturn(true);

        $telemetry = new Telemetry(
            true,
            $tracerProvider,
            $meterProvider,
            null,
            TraceContextPropagator::getInstance()
        );
        $listener = new FlushTelemetryOnRequest($telemetry);

        // 非 HTTP 的处理边界(如消息消费完成)实现同一标记接口即可复用冲刷
        $listener(new class() implements TelemetryFlushable {
        });
    }

    public function testFlushesTelemetryOnRequestFinished(): void
    {
        $meterProvider = $this->createMock(MeterProviderInterface::class);
        $meterProvider->expects($this->once())->method('forceFlush')->willReturn(true);

        $tracerProvider = $this->createMock(TracerProviderInterface::class);
        $tracerProvider->expects($this->once())->method('forceFlush')->willReturn(true);

        $telemetry = new Telemetry(
            true,
            $tracerProvider,
            $meterProvider,
            null,
            TraceContextPropagator::getInstance()
        );
        $listener = new FlushTelemetryOnRequest($telemetry);

        $listener($this->finishedEvent());
    }

    public function testIgnoresOtherEvents(): void
    {
        $meterProvider = $this->createMock(MeterProviderInterface::class);
        $meterProvider->expects($this->never())->method('forceFlush');

        $tracerProvider = $this->createMock(TracerProviderInterface::class);
        $tracerProvider->expects($this->never())->method('forceFlush');

        $telemetry = new Telemetry(
            true,
            $tracerProvider,
            $meterProvider,
            null,
            TraceContextPropagator::getInstance()
        );
        $listener = new FlushTelemetryOnRequest($telemetry);

        $listener(new RequestStarted((new Psr17Factory())->createServerRequest('GET', 'http://localhost/'), 'php'));
    }

    private function finishedEvent(): RequestFinished
    {
        $psr17 = new Psr17Factory();

        return new RequestFinished(
            $psr17->createServerRequest('GET', 'http://localhost/'),
            $psr17->createResponse(200),
            null,
            0.01,
            'php'
        );
    }

    private function createTelemetry(): Telemetry
    {
        return new Telemetry(false, null, null, null, TraceContextPropagator::getInstance());
    }
}
