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

namespace kuiper\otel\redis;

use kuiper\otel\Telemetry;
use kuiper\otel\TelemetryMetrics;
use OpenTelemetry\API\Common\Time\SystemClock;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SemConv\Attributes\DbAttributes;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use OpenTelemetry\SemConv\Attributes\ServerAttributes;
use OpenTelemetry\SemConv\Incubating\Attributes\DbIncubatingAttributes;

/**
 * Redis 命令埋点.
 *
 * 每条命令生成一个 CLIENT span（db.system.name=redis，属性含命令名），
 * 并写入 `db.client.operation.duration` 指标。
 */
final class RedisTracer
{
    private const REDIS_SYSTEM = 'redis';

    public function __construct(
        private readonly Telemetry $telemetry,
        private readonly TelemetryMetrics $metrics,
        private readonly string $serverAddress,
        private readonly int $serverPort,
    ) {
    }

    /**
     * 包裹一次 Redis 命令执行.
     *
     * @param callable(): mixed $execute 实际执行命令的闭包
     */
    public function trace(string $command, callable $execute): mixed
    {
        // 用注入的 Telemetry 实例判断，避免静态实例为空时静默跳过埋点
        if (!$this->telemetry->isStarted()) {
            return $execute();
        }
        $trimmedCommand = trim($command);
        $commandName = '' === $trimmedCommand ? 'COMMAND' : strtoupper($trimmedCommand);
        // duration 用单调时钟，span 开始时间用 epoch 纳秒
        $startMonotonic = hrtime(true);
        $startEpochNanos = SystemClock::create()->now();
        $span = $this->telemetry->tracer('kuiper.redis')
            ->spanBuilder($commandName)
            ->setSpanKind(SpanKind::KIND_CLIENT)
            ->setAttribute(DbAttributes::DB_SYSTEM_NAME, self::REDIS_SYSTEM)
            ->setAttribute(DbIncubatingAttributes::DB_SYSTEM, self::REDIS_SYSTEM)
            ->setAttribute(DbAttributes::DB_OPERATION_NAME, $commandName)
            ->setAttribute(ServerAttributes::SERVER_ADDRESS, $this->serverAddress)
            ->setAttribute(ServerAttributes::SERVER_PORT, $this->serverPort)
            ->setStartTimestamp($startEpochNanos)
            ->startSpan();

        try {
            $result = $execute();
        } catch (\Throwable $e) {
            $span->setStatus(StatusCode::STATUS_ERROR, $e->getMessage());
            $span->recordException($e);
            $span->setAttribute(ErrorAttributes::ERROR_TYPE, $e::class);
            $span->end();
            $this->metrics->recordDbOperation(
                $this->durationSeconds($startMonotonic),
                [
                    DbAttributes::DB_SYSTEM_NAME => self::REDIS_SYSTEM,
                    DbAttributes::DB_OPERATION_NAME => $commandName,
                    ErrorAttributes::ERROR_TYPE => $e::class,
                ]
            );

            throw $e;
        }

        $span->end();
        $this->metrics->recordDbOperation($this->durationSeconds($startMonotonic), [
            DbAttributes::DB_SYSTEM_NAME => self::REDIS_SYSTEM,
            DbAttributes::DB_OPERATION_NAME => $commandName,
        ]);

        return $result;
    }

    private function durationSeconds(int $startMonotonicNanos): float
    {
        return (hrtime(true) - $startMonotonicNanos) / 1_000_000_000;
    }
}
