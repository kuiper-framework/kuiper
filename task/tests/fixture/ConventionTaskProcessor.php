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

namespace kuiper\task\fixture;

use kuiper\task\ProcessorInterface;
use kuiper\task\TaskInterface;

/**
 * ConventionTask 的约定名处理器（{任务类}Processor 兜底）.
 */
class ConventionTaskProcessor implements ProcessorInterface
{
    public function process(TaskInterface $task)
    {
        return 'convention';
    }
}
