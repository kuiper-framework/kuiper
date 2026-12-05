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
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;

/**
 * 任务链路的 OpenTelemetry 埋点（自 job-queue JobTelemetry 平移，
 * 驱动无关——beanstalkd / db / redis / file 四驱动共用）：投递端
 * PRODUCER span、消费端 CONSUMER span、处理耗时直方图与消息计数，
 * 以及批量/定时的 telemetry 冲刷.
 *
 * 跨进程链路：投递端 put 时把当前 trace context 以 W3C traceparent
 * 写入 {@see \kuiper\task\AbstractTask} 的 traceContext 槽位（随
 * serialize 跨进程携带）；消费端从任务对象提取后接续同一条 trace
 * （提取不到则自起新 trace）.
 *
 * 依赖策略（0.9「依赖缺失不装配」哲学）：kuiper/otel 是 suggest
 * 可选依赖——{@see self::create()} 用 class_exists 探测，未安装返回
 * null（全部调用点 `?->` 零开销）。open-telemetry SDK 是 kuiper/otel
 * 的硬依赖，引用 SDK 类型不会在未启用 otel 的环境触发类加载：
 * 未启用时 isEnabled() 早退，SDK 类型仅出现在方法签名与启用分支里.
 *
 * 冲刷策略（批量/定时）：task-worker 常驻进程没有 HTTP 请求边界，
 * 处理完 N 个任务或距上次冲刷超过 M 秒即冲刷一次；HTTP 侧由 kuiper
 * 的 FlushTelemetryOnRequest 在 TelemetryFlushable 边界事件上补冲.
 */
final class TaskTelemetry
{
    private const SCOPE = 'kuiper.task';

    private int $processedSinceFlush = 0;

    private float $lastFlushAt;

    public function __construct(
        private readonly int $flushBatchSize = 50,
        private readonly int $flushIntervalSeconds = 30,
    ) {
        $this->lastFlushAt = microtime(true);
    }

    /**
     * 依赖探测工厂：kuiper/otel 未安装时返回 null（装配处按 null 跳过
     * 埋点接线），安装但未启用时返回实例（isEnabled() 为 false，各方法
     * 内部早退零开销）.
     */
    public static function create(): ?self
    {
        return class_exists(Telemetry::class) ? new self() : null;
    }

    public function isEnabled(): bool
    {
        return class_exists(Telemetry::class) && Telemetry::isEnabled();
    }

    /**
     * 投递端：起 PRODUCER span，返回 [span, 应写入任务 traceContext 槽位的 traceparent].
     *
     * @return array{0: ?SpanInterface, 1: ?string}
     */
    public function startPublish(string $destination, string $taskClass): array
    {
        if (!$this->isEnabled()) {
            return [null, null];
        }

        $telemetry = Telemetry::getInstance();
        if (null === $telemetry) {
            return [null, null];
        }

        $span = null;
        $traceparent = null;
        if ($telemetry->isTracingEnabled()) {
            $builder = $telemetry->tracer(self::SCOPE)
                ->spanBuilder('publish '.$destination)
                ->setSpanKind(SpanKind::KIND_PRODUCER)
                ->setAttributes([
                    'messaging.system' => 'kuiper-task',
                    'messaging.destination.name' => $destination,
                    'messaging.operation.type' => 'publish',
                    'task.class' => $taskClass,
                ]);
            $span = $builder->startSpan();
            // 激活 publish span 再注入 traceparent（用后即 detach）：
            // messaging 语义下消费端应接续 publish span（而非调用方
            // 当前上下文），无 HTTP 请求上下文的投递端（task-worker、
            // CLI）也能拿到 traceparent
            $scope = $span->activate();
            try {
                $traceparent = $telemetry->injectIntoCarrier()['traceparent'] ?? null;
            } finally {
                $scope->detach();
            }
        }

        return [$span, $traceparent];
    }

    public function endPublish(?SpanInterface $span, ?\Throwable $error): void
    {
        if (null === $span) {
            return;
        }
        self::endSpan($span, $error);
        $this->maybeFlush();
    }

    /**
     * 消费端：起 CONSUMER span，从任务对象的 traceContext 槽位提取
     * 投递端传播的 traceparent.
     */
    public function startProcess(string $destination, string $taskClass, string $taskId, ?string $traceparent = null, string $endpoint = ''): ?SpanInterface
    {
        if (!$this->isEnabled()) {
            return null;
        }

        $telemetry = Telemetry::getInstance();
        if (null === $telemetry) {
            return null;
        }
        if (!$telemetry->isTracingEnabled()) {
            return null;
        }

        $attributes = [
            'messaging.system' => 'kuiper-task',
            'messaging.destination.name' => $destination,
            'messaging.operation.type' => 'process',
            'messaging.message.id' => $taskId,
            'task.class' => $taskClass,
            'task.worker_id' => getmypid() > 0 ? (string) getmypid() : 'unknown',
        ];
        if ('' !== $endpoint) {
            $attributes['task.endpoint'] = $endpoint;
        }

        $builder = $telemetry->tracer(self::SCOPE)
            ->spanBuilder('process '.$destination)
            ->setSpanKind(SpanKind::KIND_CONSUMER)
            ->setAttributes($attributes);

        if (null !== $traceparent && '' !== $traceparent) {
            // 接续投递端 trace：提取不到时 OTel 会回落到当前上下文
            $builder = $builder->setParent($telemetry->propagator()->extract(['traceparent' => $traceparent]));
        }

        return $builder->startSpan();
    }

    /**
     * 结束消费端 span 并记录指标.
     *
     * @param string $outcome ok|retried|buried|failed-file
     */
    public function endProcess(?SpanInterface $span, ?\Throwable $error, string $outcome, float $durationSeconds, string $destination): void
    {
        if (null !== $span) {
            self::endSpan($span, $error);
        }

        $telemetry = Telemetry::getInstance();
        if (null !== $telemetry && $telemetry->isMetricsEnabled()) {
            $meter = $telemetry->meter(self::SCOPE);
            $meter->createCounter('messaging.process.messages', '{message}', '任务处理完成数')
                ->add(1, ['outcome' => $outcome, 'messaging.destination.name' => $destination]);
            $meter->createHistogram('messaging.process.duration', 's', '任务处理耗时')
                ->record($durationSeconds, ['messaging.destination.name' => $destination]);
        }

        $this->maybeFlush();
    }

    /**
     * 批量/定时冲刷：处理满 flushBatchSize 个任务，或距上次冲刷超过
     * flushIntervalSeconds，即冲刷一次.
     */
    private function maybeFlush(): void
    {
        ++$this->processedSinceFlush;
        $now = microtime(true);
        if ($this->processedSinceFlush >= $this->flushBatchSize
            || $now - $this->lastFlushAt >= $this->flushIntervalSeconds) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        $this->processedSinceFlush = 0;
        $this->lastFlushAt = microtime(true);
        if (class_exists(Telemetry::class)) {
            Telemetry::getInstance()?->flush();
        }
    }

    /**
     * 结束 span：异常时记录 exception 并置 ERROR 状态
     * （与 kuiper Telemetry::endSpan() 的语义一致）.
     */
    private static function endSpan(SpanInterface $span, ?\Throwable $error): void
    {
        if (null !== $error) {
            $span->recordException($error);
            $span->setStatus(StatusCode::STATUS_ERROR, $error->getMessage());
        }
        $span->end();
    }
}
