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

namespace kuiper\task\swoole;

use kuiper\task\AbstractQueue;
use kuiper\task\PutOptions;
use kuiper\task\TaskCapabilities;
use kuiper\task\TaskEvent;
use kuiper\task\TaskHandle;
use kuiper\task\TaskInterface;
use Psr\Log\NullLogger;

/**
 * 任务队列与分发器（swoole task 驱动）.
 *
 * HTTP worker 侧作为 {@see QueueInterface} 投递任务；
 * task worker 侧作为 {@see DispatcherInterface} 消费任务。
 * 两个角色共用同一实例（与 v0.8 一致），进程语义由 Swoole 保证。
 * 处理器注册与分发逻辑见 {@see AbstractQueue}。
 *
 * 能力位：仅 onFinish（server->finish 原生结果回传通道）；
 * delay / priority / tube / ttr / stat 均为进程内通道不支持的
 * 语义（PutOptions 相应选项非默认值时投递即抛）。
 * 投递固定由 Swoole 派发 task worker（v0.9 起不再支持指定
 * workerId——纯 swoole 概念，四存储后端形态下无统一语义）.
 */
class Queue extends AbstractQueue
{
    public const DRIVER_NAME = 'swoole';

    public function __construct(private readonly \Swoole\Server $server)
    {
        $this->setLogger(new NullLogger());
    }

    public function put(TaskInterface $task, ?PutOptions $options = null): TaskHandle
    {
        $options ??= new PutOptions();
        // 与 v0.8 一致：投递前先解析处理器，找不到立即失败而不是进队列后静默丢弃
        $this->getProcessor($task);
        $this->assertPutOptions($options);

        $taskId = $this->server->task($task, -1, $options->onFinish);
        if (!\is_int($taskId)) {
            // server 未运行 / task worker 不可用时 Swoole 返回 false：显式失败，
            // 不能退化成 id "0" 让任务静默丢失（与其他驱动投递失败一律抛一致）
            throw new \RuntimeException('Failed to dispatch task to swoole task worker (server->task() returned false): server not running or no task worker available');
        }

        return new TaskHandle((string) $taskId);
    }

    public function capabilities(): TaskCapabilities
    {
        return new TaskCapabilities(
            delay: false,
            priority: false,
            tube: false,
            ttr: false,
            stat: false,
            onFinish: true,
        );
    }

    protected function finishResult(TaskEvent $event, mixed $result): void
    {
        $this->server->finish($result);
    }
}
