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

use kuiper\event\EventListenerInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\NullLogger;

/**
 * TaskEvent → 任务分发器的桥接监听器（与 v0.8 的 TaskEventListener 同语义）.
 *
 * onTask 回调把 Swoole 事件包装成 TaskEvent 走容器的事件分发器，
 * 本监听器把它转发到 Queue（DispatcherInterface）完成处理器分发；
 * 应用可再挂 TaskEvent 监听器做前置拦截（如限流、去重）.
 */
class TaskEventListener implements EventListenerInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;

    public function __construct(private readonly DispatcherInterface $taskDispatcher)
    {
        $this->setLogger(new NullLogger());
    }

    public function __invoke(object $event): void
    {
        if (!$event instanceof TaskEvent) {
            return;
        }
        $this->taskDispatcher->dispatch($event);
    }

    public function getSubscribedEvent(): string
    {
        return TaskEvent::class;
    }
}
