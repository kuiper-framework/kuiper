<?php

declare(strict_types=1);

namespace E2eProcess;

use kuiper\task\ProcessorInterface;
use kuiper\task\TaskInterface;

/**
 * HelloTask 处理器：把执行证据落到文件（task-worker 命令进程内执行）.
 */
class HelloTaskProcessor implements ProcessorInterface
{
    public function process(TaskInterface $task)
    {
        \assert($task instanceof HelloTask);
        $dir = (string) (getenv('E2E_TASK_DIR') ?: sys_get_temp_dir());
        file_put_contents(
            $dir.'/task-result.json',
            json_encode([
                'message' => $task->message,
                'taskId' => $task->getTaskId(),
                'fromWorkerId' => $task->getFromWorkerId(),
                'traceContext' => $task->getTraceContext(),
                'pid' => getmypid(),
            ], JSON_THROW_ON_ERROR)
        );

        return 'processed:'.$task->message;
    }
}
