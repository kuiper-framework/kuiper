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
 * 任务投递接口：把任务放入 Swoole task 队列.
 *
 * 投递发生在 HTTP worker 进程；$onFinish 回调由 Swoole 原生透传，
 * 任务处理结束回传结果时在来源 worker 进程触发.
 */
interface QueueInterface
{
    /**
     * Puts task to job queue.
     *
     * @param int           $workerId 指定 task worker 进程 ID；-1 表示由 Swoole 派发
     * @param callable|null $onFinish 任务完成时的回调 function(\Swoole\Server $server, int $taskId, mixed $result)
     *
     * @return int Swoole 分配的任务 ID
     */
    public function put(TaskInterface $task, int $workerId = -1, ?callable $onFinish = null): int;
}
