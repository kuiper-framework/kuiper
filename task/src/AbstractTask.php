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
 * 任务基类：实现 taskId / 来源 worker / server 的注入式读取.
 *
 * 业务任务继承此类并添加自己的字段；对象经 Swoole task IPC
 * 序列化传输时 {@see TaskEventAwareInterface} 注入的事件尚未设置
 * （序列化发生在投递侧），task worker 分发前由框架注入.
 */
abstract class AbstractTask implements TaskInterface, TaskEventAwareInterface
{
    private ?TaskEvent $event = null;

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
