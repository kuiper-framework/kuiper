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

namespace kuiper\otel;

use function kuiper\helper\describe_error;

use OpenTelemetry\SDK\Metrics\MetricReaderInterface;

/**
 * 指标周期导出调度器.
 *
 * PHP 常驻定时线程不可用，采用「惰性节流」策略：每次记录指标后调用
 * {@see tick()}，距上次导出超过配置间隔时同步触发一次 collect。
 * 请求结束时通过 {@see shutdown()} 保证数据不丢。
 */
final class MetricScheduler
{
    /** 上次导出的时间戳（毫秒），0 表示从未导出 */
    private int $lastExportAt = 0;

    public function __construct(
        private readonly MetricReaderInterface $metricReader,
        private readonly int $intervalMs,
    ) {
    }

    /**
     * 检查是否到了导出间隔；到达则执行一次导出.
     */
    public function tick(): void
    {
        if ($this->intervalMs <= 0) {
            return;
        }
        $now = $this->currentTimeMs();
        if (0 !== $this->lastExportAt && $now - $this->lastExportAt < $this->intervalMs) {
            return;
        }
        $this->lastExportAt = $now;
        $this->collect();
    }

    /**
     * 立即导出一次（不等间隔）.
     */
    public function flush(): bool
    {
        return $this->metricReader->forceFlush();
    }

    public function shutdown(): bool
    {
        return $this->metricReader->shutdown();
    }

    private function collect(): void
    {
        try {
            $this->metricReader->collect();
        } catch (\Throwable $e) {
            // 导出失败不应影响业务请求；具体错误由 OTel SDK 内部日志记录
            error_log('[kuiper\otel] metric export failed: '.describe_error($e));
        }
    }

    private function currentTimeMs(): int
    {
        return (int) (microtime(true) * 1000);
    }
}
