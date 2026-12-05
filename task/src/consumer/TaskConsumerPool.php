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

use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\NullLogger;

/**
 * 多进程任务消费池（pcntl 实现，不依赖 ext-swoole；自 job-queue
 * JobConsumerPool 平移，驱动实例经 ConsumerInterface 解耦）.
 *
 * master 进程 fork 出 N 个 worker（槽位 = 端点 × tube 并发），每个
 * worker 里跑一个 {@see PoolWorker} 消费循环；worker 退出后 master
 * 自动拉起新进程（maxJobRequest 周期重启防内存泄漏）。
 *
 * 端点自愈：SRV 动态端点时 master 每 30s 重新解析并做槽位 diff
 * （{@see SlotPlanner}）——停掉消失端点的槽位、为新端点补位；DNS
 * 抖动保护：空解析结果不变更（避免全量重启）。
 *
 * 故障自愈（都走「退出让容器重启」路线，k8s 重建 Pod 后重新解析）：
 *  - 同一槽位连续 5 次 1 秒内短命崩溃 → master exit(1)；
 *  - 健康检查：全部 worker 超过 HealthFile::STALENESS_LIMIT 秒无
 *    消费（含启动宽限期）→ master exit(1)。
 *
 * 停止走信号：master 收 SIGTERM/SIGINT 后转发给全部 worker，worker
 * 优雅退出（处理完当前任务）；drainTimeout 内未退出升级 SIGKILL。
 */
class TaskConsumerPool implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    protected const TAG = '['.__CLASS__.'] ';

    /**
     * 同一槽位连续短命崩溃次数上限，超过则 master 退出触发容器重启.
     */
    private const MAX_SHORT_CRASHES = 5;

    /**
     * master 进程内的 workerId => pid 表（fork 后各进程独立）.
     *
     * @var array<int, int>
     */
    private array $workerPids = [];

    /**
     * @var array<int, float>
     */
    private array $workerForkTimes = [];

    /**
     * workerId => 运行槽位：master 单点持有端点事实，worker 不做自主决策.
     *
     * @var array<int, WorkerSlot>
     */
    private array $slots = [];

    /**
     * 已发 SIGTERM 等待回收的 workerId => true（端点消失/缩容，退出后不重启）.
     *
     * @var array<int, true>
     */
    private array $pendingStops = [];

    private int $nextWorkerId = 0;

    /**
     * workerId => 连续短命崩溃次数（运行超过 1 秒即清零）.
     *
     * @var array<int, int>
     */
    private array $crashCounts = [];

    private float $lastRefreshTime = 0.0;

    private float $startedAt = 0.0;

    private bool $stopping = false;

    public function __construct(
        private readonly PoolOption $option,
        private readonly ConsumerFactoryInterface $consumerFactory,
    ) {
        $this->setLogger(new NullLogger());
    }

    public function getOption(): PoolOption
    {
        return $this->option;
    }

    public function stopped(): bool
    {
        return $this->stopping;
    }

    /**
     * 启动消费池（阻塞直到全部 worker 退出）.
     *
     * @throws \RuntimeException 端点解析为空 / fork 失败
     */
    public function start(): void
    {
        if (!\function_exists('pcntl_fork')) {
            throw new \RuntimeException('task-worker-pool requires ext-pcntl');
        }
        $this->writePidfile();
        @cli_set_process_title('kuiper task pool master');
        $this->logger?->notice(self::TAG.'start task consumer pool');
        $this->installMasterSignalHandlers();

        // 初始槽位：SRV 模式用实时解析，否则用启动时的静态端点
        $endpoints = null !== $this->option->getEndpointResolver()
            ? $this->option->getEndpointResolver()->resolve()
            : $this->option->getEndpoints();
        if ([] === $endpoints) {
            // 启动期解析为空：明确失败让容器非零退出（k8s 重启），而不是
            // 静默「正常停止」——后者会表现为 CrashLoopBackOff 且日志误导
            throw new \RuntimeException('No beanstalk endpoint available at startup, consumer aborted');
        }
        $this->applyPlan($endpoints);

        $this->waitWorkers();
        $this->logger?->notice(self::TAG.'stop task consumer pool');
        $this->cleanup();
    }

    /**
     * 向 pidfile 记录的 master 进程发 SIGTERM（`task-worker-pool --stop` 用）.
     */
    public function stop(): void
    {
        $pid = $this->getPid();
        if (null === $pid) {
            $this->logger?->warning(self::TAG.'no running pool master found (pidfile missing), set '.PoolOption::class.' pidPath to enable --stop');

            return;
        }
        posix_kill($pid, SIGTERM);
        $retries = max(1, $this->option->getDrainTimeout());
        while ($retries > 0 && posix_kill($pid, 0)) {
            sleep(1);
            --$retries;
        }
        if (posix_kill($pid, 0)) {
            $this->logger?->error(self::TAG.'pool master pid='.$pid.' did not exit within drain timeout');
        } else {
            $this->logger?->notice(self::TAG.'pool master pid='.$pid.' stopped');
        }
    }

    /**
     * 执行一次槽位规划并落实：停掉端点已消失的 worker，为新端点补位.
     *
     * @param array<int, array{host: string, port: int}> $endpoints
     */
    private function applyPlan(array $endpoints): void
    {
        $plan = SlotPlanner::plan($this->slots, $endpoints, $this->option->getTubeConfig());
        foreach ($plan['stop'] as $slot) {
            $this->logger?->notice(self::TAG.'stopping worker for removed endpoint', ['worker' => (string) $slot]);
            $this->pendingStops[$slot->workerId] = true;
            if (isset($this->workerPids[$slot->workerId])) {
                posix_kill($this->workerPids[$slot->workerId], SIGTERM);
            } else {
                // 尚未 fork 或已退出：直接从槽位表移除
                unset($this->slots[$slot->workerId], $this->pendingStops[$slot->workerId]);
            }
        }
        foreach ($plan['start'] as $definition) {
            $slot = new WorkerSlot($this->nextWorkerId++, $definition['tube'], $definition['host'], $definition['port']);
            $this->logger?->notice(self::TAG.'starting worker for endpoint', ['worker' => (string) $slot]);
            $this->forkWorker($slot);
        }
    }

    /**
     * 周期刷新：重新解析端点并做槽位 diff（根治扩缩容/实例重建）.
     */
    private function refreshEndpoints(): void
    {
        if (null === $this->option->getEndpointResolver() || $this->option->getEndpointRefreshInterval() <= 0) {
            return;
        }
        $endpoints = $this->option->getEndpointResolver()->resolve();
        if ([] === $endpoints) {
            // DNS 抖动保护：空结果不触发全量重启
            $this->logger?->warning(self::TAG.'endpoint resolver returned no endpoints, keep current slots');

            return;
        }
        $this->applyPlan($endpoints);
    }

    private function installMasterSignalHandlers(): void
    {
        $stopHandler = function (): void {
            $this->stopping = true;
            $this->signalWorkers(SIGTERM);
        };
        pcntl_signal(SIGTERM, $stopHandler);
        pcntl_signal(SIGINT, $stopHandler);
    }

    private function signalWorkers(int $signal): void
    {
        foreach ($this->workerPids as $pid) {
            posix_kill($pid, $signal);
        }
    }

    private function forkWorker(WorkerSlot $slot): void
    {
        if ($this->stopping) {
            // 信号到达后不再拉起新 worker，否则它收不到停止信号变成孤儿
            return;
        }

        $pid = pcntl_fork();
        if (-1 === $pid) {
            throw new \RuntimeException("Cannot fork worker {$slot->workerId}");
        }

        if (0 === $pid) {
            $this->runWorker($slot);
            exit(0);
        }

        $this->slots[$slot->workerId] = $slot;
        $this->workerPids[$slot->workerId] = $pid;
        $this->workerForkTimes[$slot->workerId] = microtime(true);
    }

    /**
     * worker 进程入口（fork 后的子进程里执行）：槽位定义在 fork 前确定.
     */
    private function runWorker(WorkerSlot $slot): void
    {
        $this->workerPids = [];
        $this->slots = [];
        $this->stopping = false;
        $this->logger?->notice(self::TAG."start worker {$slot->workerId}", ['pid' => getmypid()]);
        try {
            $worker = new PoolWorker($slot, $this->consumerFactory, $this->option, $this->logger ?? new NullLogger());
            $worker->run();
        } catch (\Throwable $e) {
            $this->logger?->error(self::TAG."worker {$slot->workerId} crashed: ".$e->getMessage(), [
                'exception' => $e,
            ]);
            exit(1);
        }
        $this->logger?->notice(self::TAG."worker {$slot->workerId} is stopped");
    }

    /**
     * master 主循环：回收退出的 worker 并按需重新拉起；周期刷新端点槽位.
     */
    private function waitWorkers(): void
    {
        $this->lastRefreshTime = microtime(true);
        $this->startedAt = microtime(true);
        $healthFile = $this->option->getHealthFile();
        while (!$this->stopping && [] !== $this->workerPids) {
            pcntl_signal_dispatch();
            $exitedPid = pcntl_waitpid(-1, $status, WNOHANG);
            if ($exitedPid > 0) {
                $this->onWorkerExit($exitedPid);
                continue;
            }
            // 周期刷新端点槽位：扩容补位、缩容/重建回收
            if (microtime(true) - $this->lastRefreshTime >= $this->option->getEndpointRefreshInterval()) {
                $this->lastRefreshTime = microtime(true);
                $this->refreshEndpoints();
            }
            // 健康检查：全部 worker 长时间无法消费时让 master 退出
            // （容器重启 → k8s 重建 Pod → 重新解析端点），避免
            // 「进程存活但失去消费能力」的静默故障。启动宽限期：
            // worker fork 与首次消费有延迟，启动后 STALENESS_LIMIT
            // 秒内不判定（端点解析失败重启的场景由启动快速失败兜底）
            if (null !== $healthFile
                && microtime(true) > $this->startedAt + HealthFile::STALENESS_LIMIT
                && HealthFile::isStale($healthFile, time())) {
                $this->logger?->critical(self::TAG.'no worker has consumed for a while, aborting master for container restart', [
                    'health_file' => $healthFile,
                    'staleness_limit' => HealthFile::STALENESS_LIMIT,
                ]);
                exit(1);
            }
            usleep(200_000);
        }

        // 等待全部 worker 退出：超时后持续重发 SIGTERM，超过 drain 上限
        // 升级 SIGKILL（只发一次），避免孤儿 worker 脱离监管。k8s 部署时
        // 该上限应小于容器 terminationGracePeriodSeconds，给 worker 留出
        // 处理完当前任务的时间
        $deadline = microtime(true) + $this->option->getDrainTimeout();
        $killed = false;
        while ([] !== $this->workerPids) {
            pcntl_signal_dispatch();
            $exitedPid = pcntl_waitpid(-1, $status, WNOHANG);
            if ($exitedPid > 0) {
                $this->onWorkerExit($exitedPid);
                continue;
            }
            if (microtime(true) > $deadline) {
                $this->signalWorkers(SIGTERM);
                if (!$killed) {
                    $this->logger?->warning(self::TAG.'workers not exiting gracefully, sending SIGKILL', [
                        'pids' => array_values($this->workerPids),
                    ]);
                    $this->signalWorkers(SIGKILL);
                    $killed = true;
                }
            }
            usleep(100_000);
        }
    }

    /**
     * 回收一个退出的 worker：主动停（端点消失/缩容）不重启，
     * 意外崩溃按原槽位重启（周期重启也走这里）.
     */
    private function onWorkerExit(int $exitedPid): void
    {
        $workerId = array_search($exitedPid, $this->workerPids, true);
        if (false === $workerId) {
            return;
        }
        unset($this->workerPids[$workerId]);
        $this->logger?->notice(self::TAG."worker $workerId is stopped", ['pid' => $exitedPid]);
        if (isset($this->pendingStops[$workerId])) {
            // 端点消失/缩容导致的主动停：槽位随之移除，不重启
            // （workerId 永不复用，进程内记账表一并清理防残留）
            unset($this->slots[$workerId], $this->pendingStops[$workerId], $this->workerForkTimes[$workerId], $this->crashCounts[$workerId]);

            return;
        }
        $slot = $this->slots[$workerId] ?? null;
        if (null === $slot) {
            return;
        }
        if (!$this->stopping) {
            // worker 意外退出或周期重启时自动重启；启动即崩的 worker 加退避，
            // 避免 fork 风暴
            $lifespan = microtime(true) - ($this->workerForkTimes[$workerId] ?? 0);
            if ($lifespan < 1.0) {
                $this->crashCounts[$workerId] = ($this->crashCounts[$workerId] ?? 0) + 1;
                if ($this->crashCounts[$workerId] >= self::MAX_SHORT_CRASHES) {
                    // 同一槽位连续短命崩溃：master 退出让容器整体重启
                    // （k8s 会重建 Pod 并重新解析端点），避免 worker 空转
                    // 掩盖真实故障
                    $this->logger?->critical(self::TAG.'worker keeps crashing, aborting master for container restart', [
                        'worker' => (string) $slot,
                        'crashes' => $this->crashCounts[$workerId],
                    ]);
                    exit(1);
                }
                usleep(1_000_000);
            } else {
                $this->crashCounts[$workerId] = 0;
            }
            $this->forkWorker($slot);

            return;
        }
        // 停止流程中不再重启：worker 已退出，槽位随之移除（否则 SlotPlanner
        // 会认为该端点仍被覆盖而不补位，该实例将无人消费）
        unset($this->slots[$workerId], $this->workerForkTimes[$workerId], $this->crashCounts[$workerId]);
    }

    private function cleanup(): void
    {
        $pidfile = $this->option->getPidfile();
        if (null === $pidfile) {
            return;
        }
        @unlink($pidfile);
    }

    private function getPid(): ?int
    {
        $pidfile = $this->option->getPidfile();
        if (null !== $pidfile && is_file($pidfile)) {
            $pid = (int) file_get_contents($pidfile);
            if ($pid > 0) {
                return $pid;
            }
        }

        return null;
    }

    private function writePidfile(): void
    {
        $pidfile = $this->option->getPidfile();
        if (null === $pidfile) {
            return;
        }
        $dir = \dirname($pidfile);
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create pid file directory '$dir'");
        }
        file_put_contents($pidfile, (string) getmypid());
    }
}
