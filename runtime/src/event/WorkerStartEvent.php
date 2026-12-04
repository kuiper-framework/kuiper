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

namespace kuiper\runtime\event;

/**
 * worker 进程启动事件：Swoole 模式下每个 worker / task worker 进程
 * 在 onWorkerStart 时、应用容器构建完成后分发.
 *
 * 应用可在此挂 Swoole\Timer::tick 等常驻调度（v0.8 WorkerStartEvent
 * 的框架化替代：定时调度应挂在 task worker 上，避免 web worker 重复执行）.
 *
 * 事件只读：taskWorker 为 true 表示当前进程是 task worker
 * （workerId >= worker_num）.
 */
final class WorkerStartEvent
{
    public function __construct(
        private readonly int $workerId,
        private readonly bool $taskWorker,
    ) {
    }

    public function getWorkerId(): int
    {
        return $this->workerId;
    }

    public function isTaskWorker(): bool
    {
        return $this->taskWorker;
    }
}
