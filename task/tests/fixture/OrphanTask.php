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
 * 完全没有处理器的任务（getProcessor 应抛 TaskProcessorNotFoundException）.
 */
class OrphanTask extends AbstractTask
{
}
