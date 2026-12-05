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

namespace kuiper\task;

/**
 * 任务基类：实现 taskId / 来源 worker / server 的注入式读取，
 * 以及跨进程 trace 载体槽位.
 *
 * 业务任务继承此类并添加自己的字段；对象经队列 serialize 跨进程
 * 传输时 {@see TaskEventAwareInterface} 注入的事件尚未设置（序列化
 * 发生在投递侧），task worker 分发前由框架注入.
 *
 * trace 槽位（{@see $traceContext}）：装配了埋点（kuiper/otel 可选
 * 依赖，缺失不装配）时由驱动投递端写入 W3C traceparent、消费端提取
 * 接续同一条 trace——槽位是基类成员而非 TaskInterface 方法，
 * 自定义 TaskInterface 实现（不继承本基类）不受影响，退化为
 * 每任务自起新 trace.
 */
abstract class AbstractTask implements TaskInterface, TaskEventAwareInterface
{
    private ?TaskEvent $event = null;

    private ?string $traceContext = null;

    public function setTaskEvent(TaskEvent $event): void
    {
        $this->event = $event;
    }

    public function getServer(): \Swoole\Server
    {
        return $this->requireTaskEvent()->getServer();
    }

    public function getTaskId(): int
    {
        return $this->requireTaskEvent()->getTaskId();
    }

    public function getFromWorkerId(): int
    {
        return $this->requireTaskEvent()->getFromWorkerId();
    }

    /**
     * 跨进程 trace 载体（W3C traceparent）：投递端驱动注入（埋点启用时），
     * serialize 随任务对象自然携带；消费端驱动提取后接续同一条 trace.
     */
    public function getTraceContext(): ?string
    {
        return $this->traceContext;
    }

    public function setTraceContext(?string $traceContext): void
    {
        $this->traceContext = $traceContext;
    }

    /**
     * 事件在 task worker 分发前由框架注入；投递侧读取属于编程错误.
     */
    private function requireTaskEvent(): TaskEvent
    {
        if (null === $this->event) {
            throw new \LogicException(sprintf('Task event is not set yet: %s is only available inside the task worker, after dispatch', static::class));
        }

        return $this->event;
    }
}
