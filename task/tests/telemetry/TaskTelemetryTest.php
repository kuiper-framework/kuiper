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

namespace kuiper\task\telemetry;

use kuiper\otel\Telemetry;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;

class TaskTelemetryTest extends TestCase
{
    private InMemoryExporter $exporter;

    protected function setUp(): void
    {
        $this->exporter = new InMemoryExporter();
    }

    protected function tearDown(): void
    {
        // Telemetry 静态实例是进程级可变全局，测试后必须清理
        Telemetry::setInstance(null);
    }

    public function testDisabledOtelProducesNullSpanAndTraceparent(): void
    {
        Telemetry::setInstance(null);

        $telemetry = new TaskTelemetry();
        self::assertFalse($telemetry->isEnabled());
        self::assertSame([null, null], $telemetry->startPublish('default', 'App\\Task'), '未启用 otel 全部零开销');
        self::assertNull($telemetry->startProcess('default', 'App\\Task', '1'));
        $telemetry->endProcess(null, null, 'ok', 0.1, 'default');
        $telemetry->flush();

        self::assertCount(0, $this->exporter->getSpans(), '未启用时不产生 span');
    }

    public function testCreateReturnsInstanceWhenOtelInstalled(): void
    {
        self::assertInstanceOf(TaskTelemetry::class, TaskTelemetry::create());
    }

    public function testPublishSpanReturnsW3CTraceparent(): void
    {
        $this->enableTracing();

        $telemetry = new TaskTelemetry();
        [$span, $traceparent] = $telemetry->startPublish('default', 'App\\Task');

        self::assertNotNull($span);
        self::assertNotNull($traceparent, '启用 otel 时返回应写入任务槽位的 traceparent');
        self::assertMatchesRegularExpression('/^00-[0-9a-f]{32}-[0-9a-f]{16}-[0-9a-f]{2}$/', $traceparent, 'W3C traceparent 格式');

        $telemetry->endPublish($span, null);
    }

    public function testProcessSpanContinuesPublishedTrace(): void
    {
        $this->enableTracing();

        $telemetry = new TaskTelemetry();
        [$publishSpan, $traceparent] = $telemetry->startPublish('default', 'App\\Task');
        $telemetry->endPublish($publishSpan, null);

        // 模拟跨进程：消费端拿到任务对象携带的 traceparent
        $processSpan = $telemetry->startProcess('default', 'App\\Task', '42', $traceparent);
        self::assertNotNull($processSpan);
        $telemetry->endProcess($processSpan, null, 'ok', 0.01, 'default');

        $spans = $this->exporter->getSpans();
        self::assertCount(2, $spans);
        self::assertSame('publish default', $spans[0]->getName());
        self::assertSame('process default', $spans[1]->getName());
        self::assertSame($spans[0]->getTraceId(), $spans[1]->getTraceId(), '消费端 span 接续投递端同一条 trace');
        self::assertSame($spans[0]->getSpanId(), $spans[1]->getParentSpanId(), 'process span 的父 span 是 publish span');
    }

    public function testProcessSpanWithoutTraceparentStartsNewTrace(): void
    {
        $this->enableTracing();

        $telemetry = new TaskTelemetry();
        [$publishSpan] = $telemetry->startPublish('default', 'App\\Task');
        $telemetry->endPublish($publishSpan, null);

        // 自定义 TaskInterface 实现（无 traceContext 槽位）传 null：自起新 trace
        $processSpan = $telemetry->startProcess('default', 'App\\Task', '42', null);
        $telemetry->endProcess($processSpan, null, 'ok', 0.01, 'default');

        $spans = $this->exporter->getSpans();
        self::assertCount(2, $spans);
        self::assertNotSame($spans[0]->getTraceId(), $spans[1]->getTraceId(), '提取不到 traceparent 时自起新 trace');
    }

    public function testFailedProcessSpanRecordsErrorStatus(): void
    {
        $this->enableTracing();

        $telemetry = new TaskTelemetry();
        $processSpan = $telemetry->startProcess('default', 'App\\Task', '42');
        $telemetry->endProcess($processSpan, new \RuntimeException('boom'), 'buried', 0.02, 'default');

        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans);
        self::assertSame('Error', $spans[0]->getStatus()->getCode(), '异常 span 置 ERROR 状态');
        self::assertSame('boom', $spans[0]->getStatus()->getDescription());
    }

    private function enableTracing(): void
    {
        $telemetry = new Telemetry(
            true,
            new TracerProvider(new SimpleSpanProcessor($this->exporter)),
            null,
            null,
            TraceContextPropagator::getInstance(),
            true,
            false,
        );
        Telemetry::setInstance($telemetry);
    }
}
