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
 * 任务处理器：在 task worker 进程内消费任务.
 *
 * 返回非 null 值时框架调用 Swoole 的 finish() 把结果回传给
 * 来源 worker（并触发 put() 时传入的 onFinish 回调）.
 */
interface ProcessorInterface
{
    /**
     * Processes the task.
     *
     * @return mixed|void 处理结果；返回 null 表示无需回传结果
     */
    public function process(TaskInterface $task);
}
