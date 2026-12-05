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
 * 任务投递句柄：put() 的返回值.
 *
 * 持有驱动分配的任务标识（beanstalkd jobId / 文件驱动投递序号 /
 * swoole taskId），后续 {@see QueueStatInterface::stat()} 以此查询
 * 任务状态. ID 统一为字符串表示，兼容各驱动的标识形态.
 */
final class TaskHandle
{
    public function __construct(private readonly string $id)
    {
    }

    /**
     * 驱动侧的任务标识.
     */
    public function getId(): string
    {
        return $this->id;
    }
}
