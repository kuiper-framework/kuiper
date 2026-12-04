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
 * worker 进程退出事件：Swoole 模式下 worker / task worker 进程
 * 在 onWorkerStop（正常退出，如 max_request 重启、reload）时分发.
 *
 * 应用可在此清理进程内资源（停掉 WorkerStartEvent 里挂的
 * Swoole\Timer、flush telemetry 等）.
 */
final class WorkerStopEvent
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
