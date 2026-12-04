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
 * 任务分发接口：在 task worker 进程内把 TaskEvent 分发给对应处理器.
 */
interface DispatcherInterface
{
    /**
     * Dispatch task to processor.
     */
    public function dispatch(TaskEvent $event): void;
}
