<?php

declare(strict_types=1);

namespace E2eTask;

use kuiper\event\EventListenerInterface;
use kuiper\runtime\event\WorkerStartEvent;

/**
 * WorkerStartEvent 挂 Swoole Timer 的场景断言载体：
 * 仅在 task worker 上启动 200ms 周期心跳，追加写 tick 文件.
 */
#[\kuiper\event\attribute\EventListener]
class StartTimerListener implements EventListenerInterface
{
    private static bool $timerStarted = false;

    public function __invoke(object $event): void
    {
        if (!$event instanceof WorkerStartEvent) {
            return;
        }
        if (self::$timerStarted || !$event->isTaskWorker()) {
            return;
        }
        self::$timerStarted = true;

        $tickFile = (string) (getenv('E2E_TASK_DIR') ?: sys_get_temp_dir()).'/timer-ticks.log';
        \Swoole\Timer::tick(200, static function () use ($tickFile, $event): void {
            file_put_contents(
                $tickFile,
                sprintf("tick workerId=%d\n", $event->getWorkerId()),
                FILE_APPEND | LOCK_EX
            );
        });
    }

    public function getSubscribedEvent(): string
    {
        return WorkerStartEvent::class;
    }
}
