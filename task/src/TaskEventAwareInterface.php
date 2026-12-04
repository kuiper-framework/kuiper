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
 * 任务事件的载体：分发前由框架注入到任务对象上，
 * 任务对象由此获取 taskId / 来源 worker / Swoole Server.
 */
interface TaskEventAwareInterface
{
    public function setTaskEvent(TaskEvent $event): void;
}
