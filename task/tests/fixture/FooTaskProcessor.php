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
 * #[TaskProcessor] 标注的处理处理器 fixture.
 */
class FooTaskProcessor implements ProcessorInterface
{
    /**
     * @var list<TaskInterface>
     */
    public array $processed = [];

    public function process(TaskInterface $task)
    {
        $this->processed[] = $task;
        \assert($task instanceof \kuiper\task\fixture\FooTask);

        return 'foo:'.$task->arg;
    }
}
