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

use Swoole\Server;

/**
 * 后台任务对象契约.
 *
 * 任务对象由 HTTP worker 侧 new 出来（普通 DTO，可带业务字段），
 * 经 Swoole task IPC 投递到 task worker 进程，由对应的
 * {@see ProcessorInterface} 处理。taskId / fromWorkerId / server
 * 由框架在 task worker 侧分发前注入（见 {@see AbstractTask}）。
 */
interface TaskInterface extends TaskEventAwareInterface
{
    /**
     * 所属的 Swoole Server 实例（task worker 进程内可用）.
     */
    public function getServer(): Server;

    /**
     * Swoole 分配的任务 ID.
     */
    public function getTaskId(): int;

    /**
     * 投递任务来源的 worker 进程 ID.
     */
    public function getFromWorkerId(): int;
}
