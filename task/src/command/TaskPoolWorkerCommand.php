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
use kuiper\task\consumer\PoolOption;
use kuiper\task\consumer\TaskConsumerPool;
use kuiper\task\consumer\TaskPoolConfiguration;
use kuiper\task\TaskDrivers;
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * 多进程任务消费池命令（beanstalkd 驱动，与单进程 task-worker 对应）.
 *
 * master 进程按端点 × tube 并发展开槽位并 fork 消费 worker
 * （{@see TaskConsumerPool}）：SRV 动态端点周期 diff 自愈、
 * maxJobRequest 周期重启、健康文件检查、drainTimeout 优雅退出——
 * 生产 beanstalkd 多实例形态用本命令替代 task-worker.
 *
 * 用法：
 *  - `task-worker-pool`：启动消费池（阻塞）；
 *  - `task-worker-pool --tubes='default=2&important=4'`：覆盖
 *    env TASK_POOL_TUBES；
 *  - `task-worker-pool --stop`：向 pidfile 记录的 master 发 SIGTERM.
 *
 * 需要 ext-pcntl（fork 与信号）；pool bean 仅在 TASK_DRIVER=beanstalkd
 * 时由 {@see TaskPoolConfiguration} 装配——其他驱动下执行本命令
 * 会明确报错提示（pool 实例经容器探测获取，非 beanstalkd 驱动下
 * 命令本身保持可注册）.
 */
#[Component]
#[AsCommand(name: 'task-worker-pool', description: 'Run the multi-process task consumer pool (beanstalkd driver)')]
class TaskPoolWorkerCommand extends Command
{
    public function __construct(private readonly ContainerInterface $container)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('tubes', null, InputOption::VALUE_REQUIRED, "Tube config, e.g. 'default=2&important=4' (overrides ".TaskPoolConfiguration::ENV_POOL_TUBES.')')
            ->addOption('stop', null, InputOption::VALUE_NONE, 'Stop the running pool master (SIGTERM via pidfile)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!\function_exists('pcntl_fork')) {
            $output->writeln('<error>task-worker-pool requires ext-pcntl (fork and signal handling)</error>');

            return Command::FAILURE;
        }
        if (!$this->container->has(TaskConsumerPool::class) || !$this->container->has(PoolOption::class)) {
            $output->writeln('<error>task consumer pool is not configured: pool beans are only wired for '.TaskDrivers::DRIVER_BEANSTALKD.' driver (set TASK_DRIVER='.TaskDrivers::DRIVER_BEANSTALKD.')</error>');

            return Command::FAILURE;
        }
        /** @var TaskConsumerPool $pool */
        $pool = $this->container->get(TaskConsumerPool::class);
        /** @var PoolOption $option */
        $option = $this->container->get(PoolOption::class);

        if (false !== $input->getOption('stop')) {
            $pool->stop();

            return Command::SUCCESS;
        }

        $tubes = $input->getOption('tubes');
        if (\is_string($tubes) && '' !== trim($tubes)) {
            // 命令行覆盖 env（照 job-queue `queue --tubes` 语义）
            $option->setTubeConfig($tubes);
        }

        // 优雅退出（默认）：SIGTERM 时处理完当前任务再退出，避免任务中途
        // 硬死导致重复消费；drain 上限由 TASK_POOL_DRAIN_TIMEOUT 控制
        $pool->start();

        // master drain 完成、全部 worker 回收后落到这里（与 task-worker
        // 命令的 'stopped gracefully' 同款 stdout 退出证据）
        $output->writeln('task consumer pool stopped gracefully');

        return Command::SUCCESS;
    }
}
