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

/**
 * 标记"这是一个适合冲刷 telemetry 的边界".
 *
 * PHP 没有常驻定时线程，`BatchSpanProcessor` 的定时刷新不会自动触发，
 * span 与指标需要在业务边界主动冲刷。HTTP 请求的边界是
 * `kuiper\runtime\event\RequestFinished`；其他形态的处理单元（如消息队列
 * 消费者处理完一条消息）也可以让"处理完成"事件实现本接口，加入同一套
 * 冲刷机制。
 *
 * `FlushTelemetryOnRequest` 按本接口订阅（Symfony 事件分发器的 wildcard
 * 订阅支持 instanceof 匹配），因此新增实现类无需修改冲刷监听器。
 */
interface TelemetryFlushable
{
}
