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

namespace kuiper\task\event;

use kuiper\task\TaskInterface;

/**
 * 任务处理失败事件：驱动消费端在失败处置（release / bury / 失败队列
 * 文件）落地后派发（通知型，经容器事件总线分发；监听器异常不中断
 * 消费处置流程）.
 *
 * 对照 job-queue 的 JobFailedEvent 语义（profiler 埋点、失败上报、
 * 告警三类下游依赖）——跨驱动统一（beanstalkd / db / redis / file
 * 四驱动都在失败处置点派发）.
 *
 * 毒 payload（反序列化失败）没有任务对象，不派发本事件（现场已由
 * 驱动保留：bury / 失败队列文件）.
 */
final class TaskFailedEvent
{
    /**
     * 处置：声明重试（RetryException 或 FailRetry）退避重投.
     */
    public const DISPOSITION_RETRY = 'retry';

    /**
     * 处置：bury（beanstalkd / db / redis，需人工 kick 或按保留策略清理）.
     */
    public const DISPOSITION_BURIED = 'buried';

    /**
     * 处置：文件驱动失败队列文件（queue.txt.failed，可重放）.
     */
    public const DISPOSITION_FAILED_FILE = 'failed-file';

    public function __construct(
        /**
         * 处理失败的任务对象.
         */
        public readonly TaskInterface $task,
        /**
         * 驱动名（beanstalkd / db / redis / file，与 TaskDrivers 常量值一致）.
         */
        public readonly string $driver,
        /**
         * 队列侧任务标识（beanstalkd jobId / db 行 id / redis 任务 id / 文件驱动消费序号）.
         */
        public readonly string $taskId,
        /**
         * 处理器抛出的异常.
         */
        public readonly \Throwable $throwable,
        /**
         * 处置方式（DISPOSITION_* 常量之一）.
         */
        public readonly string $disposition,
    ) {
    }
}
