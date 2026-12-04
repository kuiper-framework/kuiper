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
 * 无任何处理器标注，按 {任务类}Processor 约定兜底的任务.
 */
class ConventionTask extends AbstractTask
{
}
