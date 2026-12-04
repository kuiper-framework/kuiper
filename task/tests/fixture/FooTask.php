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

/**
 * 投递侧访问 taskId 应失败的任务（未注入 TaskEvent）.
 */
class FooTask extends AbstractTask
{
    public function __construct(public readonly string $arg)
    {
    }
}
