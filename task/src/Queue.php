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

use Psr\Log\NullLogger;

/**
 * 任务队列与分发器（swoole task 驱动）.
 *
 * HTTP worker 侧作为 {@see QueueInterface} 投递任务；
 * task worker 侧作为 {@see DispatcherInterface} 消费任务。
 * 两个角色共用同一实例（与 v0.8 一致），进程语义由 Swoole 保证。
 * 处理器注册与分发逻辑见 {@see AbstractQueue}。
 */
class Queue extends AbstractQueue
{
    public function __construct(private readonly \Swoole\Server $server)
    {
        $this->setLogger(new NullLogger());
    }

    public function put(TaskInterface $task, int $workerId = -1, ?callable $onFinish = null): int
    {
        // 与 v0.8 一致：投递前先解析处理器，找不到立即失败而不是进队列后静默丢弃
        $this->getProcessor($task);

        $taskId = $this->server->task($task, $workerId, $onFinish);

        return \is_int($taskId) ? $taskId : 0;
    }

    protected function finishResult(TaskEvent $event, mixed $result): void
    {
        $this->server->finish($result);
    }
}
