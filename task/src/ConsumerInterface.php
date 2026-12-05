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
 * 任务消费接口：取一批待处理任务并分发给处理器.
 *
 * 与 {@see QueueInterface}（投递缝）配对的消费缝：常驻进程
 * （task-worker 命令）只依赖本接口，自定义驱动（如 DB 队列）
 * 同时实现两个接口即可接入，无须改动命令与装配代码.
 */
interface ConsumerInterface
{
    /**
     * Consumes a batch of pending tasks.
     *
     * @param callable|null $shouldStop 每个任务处理前调用；
     *                                  返回 true 时停止消费，剩余任务留在队列（下次消费继续）
     *
     * @return int 本次处理的任务数
     */
    public function consume(?callable $shouldStop = null): int;
}
