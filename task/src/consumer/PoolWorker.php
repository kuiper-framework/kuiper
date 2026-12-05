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

namespace kuiper\task\consumer;

use Psr\Log\LoggerInterface;

/**
 * 消费编排池的 worker 进程入口（pcntl fork 后的子进程内执行）.
 *
 * 与单进程形态（task-worker 命令）的差异：
 *  - 槽位在 fork 前由 master 确定（端点 × tube），驱动实例在本进程内
 *    经 {@see ConsumerFactoryInterface} 构造（连接不跨 fork）；
 *  - maxJobRequest 周期重启：处理满 N 个任务正常返回（master 按原
 *    槽位重新拉起），防长生命周期内存泄漏；
 *  - SIGTERM / SIGINT 优雅退出：当前任务处理完即停（ConsumerInterface
 *    的 shouldStop 语义保证正在处理的任务不被打断），队列剩余任务
 *    留给其他 worker / 重启后的进程.
 *
 * 每次消费循环正常返回（含 reserve 空闲超时）都刷新健康文件——
 * master 周期检查 staleness，全部 worker 长时间无消费时退出触发
 * 容器重启（见 {@see HealthFile}）.
 */
final class PoolWorker
{
    private const TAG = '[PoolWorker] ';

    private bool $stopped = false;

    public function __construct(
        private readonly WorkerSlot $slot,
        private readonly ConsumerFactoryInterface $factory,
        private readonly PoolOption $option,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * worker 主循环；正常返回表示该退出（maxJobRequest 用尽或收到
     * 停止信号），调用方（fork 子进程入口）负责 exit.
     */
    public function run(): void
    {
        @cli_set_process_title(sprintf('task-pool worker %d on %s', $this->slot->workerId, (string) $this->slot));
        $this->installSignalHandlers();
        $healthFile = $this->option->getHealthFile();
        // worker 就绪即刷新健康文件：避免 master 启动窗口内文件不存在被误判
        if (null !== $healthFile) {
            HealthFile::touch($healthFile, $this->slot->workerId);
        }
        // 驱动实例在 worker 进程内构造（fork 后）：连接类资源不跨进程继承
        $consumer = $this->factory->create($this->slot->tube, $this->slot->host, $this->slot->port);
        $this->logger->info(self::TAG.'worker started', [
            'workerId' => $this->slot->workerId,
            'endpoint' => $this->slot->host.':'.$this->slot->port,
            'tube' => $this->slot->tube,
            'maxJobRequest' => $this->option->getMaxJobRequest(),
        ]);

        $maxJobRequest = $this->option->getMaxJobRequest();
        while ($maxJobRequest > 0 && !$this->stopped) {
            pcntl_signal_dispatch();
            try {
                $processed = $consumer->consume($this->shouldStop(...));
            } catch (\Throwable $e) {
                if ($this->isStopped()) {
                    // 停止信号打断了阻塞中的 reserve（EINTR → 驱动抛连接
                    // 类异常）：属正常退出路径，不算故障——真连接故障在
                    // 无停止信号时保持向上传播（worker 崩溃退出，master
                    // 计数重启）。注意 $stopped 由异步信号 handler 置位
                    break;
                }
                throw $e;
            }
            // consume 正常返回（无论 0 还是 N）= reserve 成功或干净超时，
            // 证明与实例通信正常：刷新健康文件；连接类异常直接向上传播
            // （worker 崩溃退出，master 计数重启）
            if (null !== $healthFile) {
                HealthFile::touch($healthFile, $this->slot->workerId);
            }
            if ($processed > 0) {
                $maxJobRequest -= $processed;
            } elseif (!$this->stopped) {
                // 队列空闲：按 sleepInterval 节奏轮询（SIGTERM 会中断 sleep）
                sleep($this->option->getSleepInterval());
            }
        }

        $this->logger->info(self::TAG.'worker stopped', ['workerId' => $this->slot->workerId]);
    }

    /**
     * 优雅退出信号：置停止标记，当前任务处理完后循环退出.
     */
    private function installSignalHandlers(): void
    {
        if (!\function_exists('pcntl_signal')) {
            $this->logger->warning(self::TAG.'ext-pcntl not available: graceful shutdown disabled');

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
     * 停止标记读取（$stopped 由异步信号 handler 在任意时刻置位，
     * 经方法读取避免调用点的值推断）.
     */
    private function isStopped(): bool
    {
        return $this->stopped;
    }
}
