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

namespace kuiper\task\exception;

/**
 * 找不到任务对应的处理器（put() 投递时立即抛出，避免任务进队列后无人消费）.
 */
class TaskProcessorNotFoundException extends \RuntimeException
{
}
