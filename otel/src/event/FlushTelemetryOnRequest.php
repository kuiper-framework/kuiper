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
use kuiper\runtime\event\TelemetryFlushable;

/**
 * 请求结束时冲刷 OpenTelemetry 数据.
 *
 * PHP 没有常驻定时线程：`BatchSpanProcessor` 的定时刷新在 PHP 里不会自动
 * 触发，指标也只有在被记录时才惰性调度导出。常驻进程（Swoole / FrankenPHP）
 * 里若不在请求边界冲刷，span 与业务指标会一直滞留到进程退出。
 *
 * 监听 {@see TelemetryFlushable} 标记接口：实现该接口的事件（HTTP 的
 * `kuiper\runtime\event\RequestFinished`、消息消费者处理完一条消息的事件等）
 * 都会在结束时触发冲刷。Symfony 事件分发器的 wildcard 订阅按 `instanceof`
 * 匹配，新增实现类无需修改本监听器。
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
        return [TelemetryFlushable::class];
    }

    /**
     * {@inheritdoc}
     */
    public function __invoke(object $event): void
    {
        if (!$event instanceof TelemetryFlushable) {
            return;
        }

        $this->telemetry->flush();
    }
}
