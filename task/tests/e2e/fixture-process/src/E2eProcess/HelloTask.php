<?php

declare(strict_types=1);

namespace E2eProcess;

use kuiper\task\AbstractTask;

/**
 * HTTP 侧投递的任务：处理器落结果文件供断言.
 */
class HelloTask extends AbstractTask
{
    public function __construct(public readonly string $message)
    {
    }
}
