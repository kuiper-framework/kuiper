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

use kuiper\task\AbstractTask;
use kuiper\task\attribute\TaskProcessor;

/**
 * #[TaskProcessor] 标注的任务（处理器为 FooTaskProcessor）.
 */
#[TaskProcessor(FooTaskProcessor::class)]
class MarkedTask extends AbstractTask
{
    public function __construct(public readonly int $value)
    {
    }
}
