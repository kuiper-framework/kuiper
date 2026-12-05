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

namespace kuiper\task\command;

use kuiper\di\attribute\Component;

use function kuiper\helper\env;

use kuiper\runtime\event\WorkerStartEvent;
use kuiper\runtime\event\WorkerStopEvent;
use kuiper\task\ConsumerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * 后台任务常驻消费进程（进程文件驱动）.
 *
 * 循环消费任务队列（{@see ConsumerInterface}），执行处理器（复用 swoole
 * 驱动同一套 ProcessorInterface / #[TaskProcessor] 体系）。进程模型下的
 * 部署形态：与 HTTP 进程分开的独立常驻进程；容器编排里用 sidecar 容器
 * 与 HTTP 容器共享任务队列目录（`application.task.queue_path`）.
 *
 * SIGTERM / SIGINT 优雅退出：当前任务处理完后停止，队列里剩余任务留给
 * 下次启动（需要 ext-pcntl；缺失时只能 kill -9，正在处理的批次留在
 * processing 文件、下次启动自动回收）.
 *
 * 进程启动 / 退出时向事件总线发 {@see WorkerStartEvent}（workerId=0、
 * taskWorker=true）与 {@see WorkerStopEvent}，应用监听器可做预热与清理
 * （注意：文件驱动进程没有 Swoole 事件循环，挂 Swoole\Timer 的监听器
 * 在此形态下不可用）.
 *
 * 轮询间隔由 env `TASK_POLL_INTERVAL` 控制（秒，默认 1）.
 */
#[Component]
#[AsCommand(name: 'task-worker', description: 'Run the background task worker (process file driver)')]
class TaskWorkerCommand extends Command
{
    private const TAG = '['.__CLASS__.'] ';

    /**
     * 轮询间隔秒数 env 键（队列空闲时的消费节奏）.
     */
    public const ENV_POLL_INTERVAL = 'TASK_POLL_INTERVAL';

    private bool $stopped = false;

    public function __construct(
        private readonly ConsumerInterface $taskConsumer,
        private readonly LoggerInterface $logger,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('once', null, InputOption::VALUE_NONE, 'Consume one batch of pending tasks and exit');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $pollInterval = $this->resolvePollInterval();
        $this->installSignalHandlers();
        $this->dispatchLifecycleEvent(new WorkerStartEvent(0, true), $output);

        try {
            do {
                $processed = $this->taskConsumer->consume($this->shouldStop(...));
                $this->logger->notice(self::TAG."consumed $processed task(s)");
                if (true === $input->getOption('once')) {
                    return Command::SUCCESS;
                }
                if (!$this->stopped) {
                    sleep($pollInterval);
                }
            } while (!$this->stopped);

            $output->writeln('task worker stopped gracefully');
            $this->logger->notice(self::TAG.'task worker stopped');

            return Command::SUCCESS;
        } finally {
            $this->dispatchLifecycleEvent(new WorkerStopEvent(0, true), $output);
        }
    }

    private function resolvePollInterval(): int
    {
        $interval = env(self::ENV_POLL_INTERVAL);
        if (\is_string($interval) && '' !== $interval && (int) $interval > 0) {
            return (int) $interval;
        }

        return 1;
    }

    /**
     * 优雅退出信号：置停止标记，当前任务处理完后循环退出.
     * 处理中的任务不被打断（对照 sync-daemon 的 SIGTERM 语义）.
     */
    private function installSignalHandlers(): void
    {
        if (!\function_exists('pcntl_signal')) {
            $this->logger->warning(self::TAG.'ext-pcntl not available: graceful shutdown disabled, SIGTERM will kill the process');

            return;
        }
        pcntl_async_signals(true);
        foreach ([SIGTERM, SIGINT] as $signal) {
            pcntl_signal($signal, function (): void {
                $this->logger->notice(self::TAG.'shutting down... (finish current task first)');
                $this->stopped = true;
            });
        }
    }

    private function shouldStop(): bool
    {
        return $this->stopped;
    }

    /**
     * 生命周期事件经容器事件总线分发；无事件组件或监听器异常
     * 都不能中断命令本身.
     */
    private function dispatchLifecycleEvent(object $event, OutputInterface $output): void
    {
        if (null === $this->eventDispatcher) {
            return;
        }
        try {
            $this->eventDispatcher->dispatch($event);
        } catch (\Throwable $e) {
            $message = sprintf('lifecycle event %s dispatch failed: %s', get_class($event), $e->getMessage());
            $this->logger->error(self::TAG.$message, ['exception' => $e]);
            $output->writeln("<error>$message</error>");
        }
    }
}
