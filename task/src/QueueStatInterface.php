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
 * 任务状态查询缝：按投递句柄查询任务生命周期状态.
 *
 * 与 {@see QueueInterface}（投递缝）、{@see ConsumerInterface}（消费缝）
 * 并列的第三条接口缝，capability `stat` 为 true 的驱动同时实现本接口
 * （beanstalkd 原生 stats-job / db 天然表记录；file、swoole 不支持）.
 * 应用经容器按类型注入或 `instanceof` 探测后使用.
 */
interface QueueStatInterface
{
    /**
     * Queries the lifecycle state of a submitted task.
     *
     * @return TaskStat|null 任务状态快照；任务已不存在（被消费完成、
     *                       已被删除或超出保留窗口）时返回 null
     */
    public function stat(TaskHandle $handle): ?TaskStat;
}
