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

use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Logs\LogRecordExporterInterface;
use OpenTelemetry\SDK\Logs\ReadableLogRecord;

/**
 * 测试用日志导出器：记录 export/flush/shutdown 调用.
 *
 * 供 shutdown flush 调用链断言使用（不发送网络请求）。
 */
final class RecordingLogsExporter implements LogRecordExporterInterface
{
    public bool $flushCalled = false;

    public bool $shutdownCalled = false;

    /** @var list<ReadableLogRecord> */
    public array $exported = [];

    public function export(iterable $batch, ?CancellationInterface $cancellation = null): FutureInterface
    {
        foreach ($batch as $record) {
            $this->exported[] = $record;
        }

        return new CompletedFuture(true);
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        $this->flushCalled = true;

        return true;
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        $this->shutdownCalled = true;

        return true;
    }
}
