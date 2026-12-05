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
 * 任务投递接口：把任务放入后台任务队列（投递缝）.
 *
 * 驱动无关的统一投递语义：投递选项（{@see PutOptions}）携带
 * delay / priority / tube / ttr / onFinish，返回 {@see TaskHandle}
 * 供状态查询（{@see QueueStatInterface}）. 各驱动经
 * {@see capabilities()} 声明支持的能力位，不支持的选项非默认值时
 * put() 抛 {@see exception\UnsupportedCapabilityException}
 * （能力错配 fail-fast）.
 *
 * 与 {@see ConsumerInterface}（消费缝）配对；自定义驱动（如 DB 队列）
 * 同时实现两个接口即可接入，无须改动 task-worker 命令与装配代码.
 */
interface QueueInterface
{
    /**
     * Puts a task to the queue.
     *
     * @param PutOptions|null $options 投递选项；null 等价默认选项
     *                                 （立即投递、驱动默认优先级、default tube）
     */
    public function put(TaskInterface $task, ?PutOptions $options = null): TaskHandle;

    /**
     * Declares the capabilities supported by this driver.
     */
    public function capabilities(): TaskCapabilities;
}
