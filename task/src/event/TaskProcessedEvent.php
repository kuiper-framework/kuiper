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
 * 任务处理成功事件：驱动消费端 delete 落地后派发（通知型，经容器
 * 事件总线分发；监听器异常不中断消费处置流程）.
 *
 * 对照 job-queue 的 AfterProcessJobEvent 语义——跨驱动统一（beanstalkd
 * / db / redis / file 四驱动都在成功处置点派发）.
 */
final class TaskProcessedEvent
{
    public function __construct(
        /**
         * 处理成功的任务对象.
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
    ) {
    }
}
