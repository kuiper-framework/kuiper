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

namespace kuiper\db\otel;

use kuiper\db\event\StatementQueriedEvent;
use kuiper\db\Statement;
use kuiper\event\EventListenerInterface;
use kuiper\otel\Telemetry;
use kuiper\otel\TelemetryMetrics;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SemConv\Attributes\DbAttributes;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use OpenTelemetry\SemConv\Incubating\Attributes\DbIncubatingAttributes;
use PDO;
use Psr\Log\LoggerInterface;
use Webmozart\Assert\Assert;

/**
 * 数据库查询埋点：监听 `StatementQueriedEvent`，生成 CLIENT span
 * （属性参照 OpenTelemetry 数据库语义约定）并记录查询指标.
 *
 * span 属性同时写入新旧两代属性名：
 * - 新：db.system.name / db.query.text / db.operation.name / error.type
 * - 旧：db.system / db.statement（部分工具仍按旧名查询）
 */
final class TraceDbQuery implements EventListenerInterface
{
    /** db.query.text / db.statement 的最大长度，防止把大 SQL 全量上报 */
    private const MAX_STATEMENT_LENGTH = 1000;

    /** 驱动名在每个进程内恒定，首次解析后缓存，避免每次查询借还连接 */
    private ?string $dbType = null;

    public function __construct(
        private readonly Telemetry $telemetry,
        private readonly TelemetryMetrics $metrics,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(object $event): void
    {
        if (!Telemetry::isEnabled()) {
            return;
        }
        try {
            $this->trace($event);
        } catch (\Throwable $e) {
            // 埋点失败不能影响业务查询：吞掉异常并记录，方便排查
            $this->logger->warning('trace db query failed', ['exception' => $e]);
        }
    }

    private function trace(object $event): void
    {
        Assert::isInstanceOf($event, StatementQueriedEvent::class);
        /** @var StatementQueriedEvent $event */
        $statement = $event->getStatement();
        if (!$statement instanceof Statement) {
            return;
        }

        $sql = $statement->getStatement();
        $operation = self::extractOperation($sql);
        $dbType = $this->dbType ??= $this->resolveDbType($statement);
        $durationSeconds = microtime(true) - $statement->getStartTime();

        $tracer = $this->telemetry->tracer('kuiper.db');
        $span = $tracer
            ->spanBuilder(sprintf('%s on %s', $operation, $dbType))
            ->setSpanKind(SpanKind::KIND_CLIENT)
            // 事件在查询结束后派发，用查询真实的开始时间作为 span 开始时间
            ->setStartTimestamp((int) ($statement->getStartTime() * 1_000_000_000))
            ->setAttribute(DbAttributes::DB_SYSTEM_NAME, $dbType)
            ->setAttribute(DbIncubatingAttributes::DB_SYSTEM, $dbType)
            ->setAttribute(DbAttributes::DB_OPERATION_NAME, $operation)
            ->setAttribute(DbAttributes::DB_QUERY_TEXT, self::truncate($sql))
            ->setAttribute(DbIncubatingAttributes::DB_STATEMENT, self::truncate($sql))
            ->startSpan();

        $attributes = [
            DbAttributes::DB_SYSTEM_NAME => $dbType,
            DbAttributes::DB_OPERATION_NAME => $operation,
        ];
        $exception = $event->getException();
        if (null !== $exception) {
            $span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());
            $span->recordException($exception);
            $span->setAttribute(ErrorAttributes::ERROR_TYPE, $exception::class);
            $attributes[ErrorAttributes::ERROR_TYPE] = $exception::class;
        }
        $span->end();

        $this->metrics->recordDbOperation($durationSeconds, $attributes);
    }

    public function getSubscribedEvent(): string
    {
        return StatementQueriedEvent::class;
    }

    /**
     * 从连接上读取 PDO 驱动名（mysql、pgsql、sqlite 等）.
     */
    private function resolveDbType(Statement $statement): string
    {
        $dbType = 'other_sql';
        $statement->withConnection(static function ($connection) use (&$dbType): void {
            $driver = $connection->getAttribute(\PDO::ATTR_DRIVER_NAME);
            if (is_string($driver) && '' !== $driver) {
                $dbType = $driver;
            }
        });

        return $dbType;
    }

    private static function extractOperation(string $sql): string
    {
        if (1 === preg_match('/^\s*([a-zA-Z]+)/', $sql, $matches)) {
            return strtoupper($matches[1]);
        }

        return 'OTHER';
    }

    private static function truncate(string $sql): string
    {
        $normalized = preg_replace('/\s+/', ' ', $sql) ?? $sql;
        $length = mb_strlen($normalized);
        if ($length <= self::MAX_STATEMENT_LENGTH) {
            return $normalized;
        }

        return mb_substr($normalized, 0, self::MAX_STATEMENT_LENGTH).sprintf('...(with %d chars)', $length);
    }
}
