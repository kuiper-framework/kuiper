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

use kuiper\task\db\DbQueue;
use kuiper\task\QueueInterface;
use kuiper\task\TaskHandle;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * db 驱动 buried 任务清理命令（buried 保留策略的运维入口）.
 *
 * 只在 `TASK_DRIVER=db` 时由 {@see \\kuiper\\task\\db\\DbTaskConfiguration}
 * 经 application.commands 注册；其他驱动下容器无此命令.
 *
 * buried 任务（毒 payload / 重试超限 / 处理失败）不自动清理——保留
 * 现场供排查，按保留策略用本命令删除（建议运维侧 cron 周期执行）；
 * 需要重放某个任务时用 `--kick` 踢回 ready 重新投递.
 *
 * 用法：
 *   task-cleanup                         # 删除 7 天前的 buried 任务
 *   task-cleanup --buried-days=30        # 按保留窗口删除
 *   task-cleanup --dry-run               # 只预览数量，不删除
 *   task-cleanup --kick=42               # 把 buried 任务 42 踢回 ready
 */
#[AsCommand(name: 'task-cleanup', description: 'Clean up buried tasks of the db task driver (TASK_DRIVER=db)')]
class TaskCleanupCommand extends Command
{
    public function __construct(
        private readonly QueueInterface $queue,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('buried-days', null, InputOption::VALUE_REQUIRED, 'Delete buried tasks not updated for N days', '7')
            ->addOption('kick', null, InputOption::VALUE_REQUIRED, 'Move the buried task with the given id back to ready (re-deliver)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would be cleaned without deleting');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $queue = $this->queue instanceof DbQueue ? $this->queue : null;
        if (null === $queue) {
            $output->writeln('<error>task-cleanup only works with the db task driver: set TASK_DRIVER=db</error>');

            return Command::FAILURE;
        }

        $kickId = $input->getOption('kick');
        if (\is_string($kickId) && '' !== $kickId) {
            return $this->kick($queue, $kickId, $output);
        }

        $daysOption = $input->getOption('buried-days');
        \assert(\is_string($daysOption));
        $days = (int) $daysOption;
        if ($days < 0) {
            $output->writeln('<error>--buried-days must be >= 0</error>');

            return Command::INVALID;
        }

        $pending = $queue->countBuried($days);
        if ((bool) $input->getOption('dry-run')) {
            $output->writeln(sprintf('%d buried task(s) older than %d day(s) would be deleted', $pending, $days));

            return Command::SUCCESS;
        }
        $purged = $queue->purgeBuried($days);
        $output->writeln(sprintf('deleted %d buried task(s) older than %d day(s)', $purged, $days));

        return Command::SUCCESS;
    }

    private function kick(DbQueue $queue, string $kickId, OutputInterface $output): int
    {
        $taskId = (int) $kickId;
        if ($taskId <= 0 || (string) $taskId !== $kickId) {
            $output->writeln('<error>--kick expects a numeric task id</error>');

            return Command::INVALID;
        }
        if ($queue->kick(new TaskHandle($kickId))) {
            $output->writeln(sprintf('task %s kicked back to ready', $kickId));

            return Command::SUCCESS;
        }
        $output->writeln(sprintf('<error>task %s not found or not in buried state</error>', $kickId));

        return Command::FAILURE;
    }
}
