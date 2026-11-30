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

namespace kuiper\otel\event;

use kuiper\event\EventSubscriberInterface;
use kuiper\otel\Telemetry;
use kuiper\runtime\event\RequestFinished;

/**
 * 请求结束时冲刷 OpenTelemetry 数据.
 *
 * PHP 没有常驻定时线程：`BatchSpanProcessor` 的定时刷新在 PHP 里不会自动
 * 触发，指标也只有在被记录时才惰性调度导出。常驻进程（Swoole / FrankenPHP）
 * 里若不在请求边界冲刷，span 与业务指标会一直滞留到进程退出。
 *
 * 监听 runtime 的请求结束事件（`kuiper\runtime\event\RequestFinished`），
 * 在每个请求结束时把 span 与指标同步发出去。
 *
 * 该监听器由 {@see \kuiper\otel\OtelConfiguration} 自动注册，
 * 业务无需配置。
 */
final class FlushTelemetryOnRequest implements EventSubscriberInterface
{
    public function __construct(private readonly Telemetry $telemetry)
    {
    }

    /**
     * {@inheritdoc}
     */
    public function getSubscribedEvents(): array
    {
        return [RequestFinished::class];
    }

    /**
     * {@inheritdoc}
     */
    public function __invoke(object $event): void
    {
        if (!$event instanceof RequestFinished) {
            return;
        }

        $this->telemetry->flush();
    }
}
