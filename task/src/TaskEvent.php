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

use kuiper\event\StoppableEventTrait;
use Psr\EventDispatcher\StoppableEventInterface;
use Swoole\Server;

/**
 * 任务分发事件：Swoole onTask 回调包装成此事件，
 * 走容器的事件分发器交给订阅者（框架内置的 TaskEventListener
 * 转发到 {@see DispatcherInterface}，应用也可挂自己的监听器前置处理）.
 *
 * 事件在 task worker 进程内创建，不跨进程传输；
 * 跨进程传输的是 {@see TaskEvent::getData()} 携带的任务对象.
 */
final class TaskEvent implements StoppableEventInterface
{
    use StoppableEventTrait;

    private ?Server $server = null;

    public function __construct(
        private readonly int $taskId,
        private readonly int $fromWorkerId,
        /**
         * 投递的任务对象（TaskInterface 实现）.
         */
        private readonly mixed $data,
    ) {
    }

    public function getServer(): Server
    {
        if (null === $this->server) {
            throw new \LogicException('TaskEvent server is not set');
        }

        return $this->server;
    }

    public function setServer(Server $server): void
    {
        $this->server = $server;
    }

    public function getTaskId(): int
    {
        return $this->taskId;
    }

    public function getFromWorkerId(): int
    {
        return $this->fromWorkerId;
    }

    public function getData(): mixed
    {
        return $this->data;
    }
}
