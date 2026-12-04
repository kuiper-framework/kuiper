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
 * 闭包式任务处理器（测试或一次性任务场景）.
 */
final class CallbackProcessor implements ProcessorInterface
{
    public function __construct(private readonly \Closure $callback)
    {
    }

    public function process(TaskInterface $task)
    {
        return ($this->callback)($task);
    }
}
