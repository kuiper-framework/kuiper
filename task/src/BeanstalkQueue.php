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

namespace kuiper\task;

use kuiper\task\exception\RetryException;
use Pheanstalk\Exception\DeadlineSoonException;
use Pheanstalk\Exception\JobNotFoundException;
use Pheanstalk\Pheanstalk;
use Pheanstalk\Values\Job as BeanstalkJob;
use Pheanstalk\Values\JobId;
use Pheanstalk\Values\Timeout;
use Pheanstalk\Values\TubeName;
use Psr\Log\NullLogger;

/**
 * 任务队列（beanstalkd 驱动）.
 *
 * 语义映射（吸收 job-queue 已验证经验，数据格式与 job-queue 旧格式
 * 不兼容——用 task 的 serialize 强类型 DTO，与文件驱动同源）：
 *  - put → pheanstalk put(serialize(task), priority, delay, ttr) 到 tube；
 *  - consume → watch tube + reserveWithTimeout；成功 delete；
 *  - 处理器抛 {@see RetryException} → release（退避 delay），重试上限
 *    以 beanstalkd 原生 releases 计数判断（releases > maxRetries 才
 *    bury，maxRetries=N 时总运行 N+2 次，与 job-queue 现网语义一致，
 *    无需自建 attempts 字段）；
 *  - 未声明重试的处理失败 → bury（毒任务兜底，需人工 kick）；
 *  - stat → stats-job 生命周期计数映射 {@see TaskStat}。
 *
 * 连接策略：单端点惰性连接（首次 put/reserve 时建立）；连接类异常
 * 直接向上传播（put 端抛给应用、consume 端中断 task-worker 进程由
 * 容器重启接管）——SRV 发现 / 多端点故障转移 / 端点自愈 / 埋点作为
 * 增强不在本期（接口已预留，见组件文档）.
 *
 * 部署依赖：独立 beanstalkd 服务；k8s 下需挂载持久卷并带 `-b`
 * binlog 参数（否则 beanstalkd 重启丢任务）.
 */
final class BeanstalkQueue extends AbstractQueue implements ConsumerInterface, QueueStatInterface
{
    public const DRIVER_NAME = 'beanstalkd';

    protected const TAG = '['.__CLASS__.'] ';

    /**
     * reserve 超时秒数：空闲时让出控制权给消费循环的轮询节奏
     * （与 job-queue JobConsumer::grabJob 同参）.
     */
    private const RESERVE_TIMEOUT = 1;

    /**
     * 投递默认优先级（beanstalkd 惯例，与 job-queue 同值）.
     */
    private const DEFAULT_PRIORITY = 1024;

    /**
     * 投递默认可见性超时秒数（PutOptions::ttr 为 null 时使用）.
     */
    private const DEFAULT_TTR = 60;

    private const CONNECT_TIMEOUT_SECONDS = 2;

    private ?Pheanstalk $pheanstalk = null;

    private bool $tubeWatched = false;

    public function __construct(
        private readonly string $host,
        private readonly int $port = 11300,
        private readonly string $tube = PutOptions::DEFAULT_TUBE,
    ) {
        $this->setLogger(new NullLogger());
    }

    public function put(TaskInterface $task, ?PutOptions $options = null): TaskHandle
    {
        $options ??= new PutOptions();
        // 与其他驱动一致：投递前先解析处理器，找不到立即失败而不是进队列后静默丢弃
        $this->getProcessor($task);
        $this->assertPutOptions($options);

        // PutOptions::tube 的 'default' 是「未指定」占位：映射到驱动配置的
        // 默认 tube；显式指定的 tube 直接使用
        $tube = PutOptions::DEFAULT_TUBE !== $options->tube ? $options->tube : $this->tube;
        $pheanstalk = $this->getPheanstalk();
        $pheanstalk->useTube(new TubeName($tube));
        $jobId = $pheanstalk->put(
            serialize($task),
            $options->priority ?? self::DEFAULT_PRIORITY,
            $options->delay,
            $options->ttr ?? self::DEFAULT_TTR,
        );

        return new TaskHandle($jobId->getId());
    }

    public function capabilities(): TaskCapabilities
    {
        // delay/priority/tube/ttr/stat 全原生；onFinish 无结果回传通道
        return new TaskCapabilities(
            delay: true,
            priority: true,
            tube: true,
            ttr: true,
            stat: true,
            onFinish: false,
        );
    }

    public function consume(?callable $shouldStop = null): int
    {
        $pheanstalk = $this->watchTube();
        $processed = 0;
        while (null === $shouldStop || !$shouldStop()) {
            $job = $this->reserve($pheanstalk);
            if (null === $job) {
                // reserve 超时无任务：返回控制权给轮询循环（task-worker 命令）
                break;
            }
            if ($this->processJob($pheanstalk, $job)) {
                ++$processed;
            }
        }

        return $processed;
    }

    public function stat(TaskHandle $handle): ?TaskStat
    {
        try {
            $stats = $this->getPheanstalk()->statsJob(new JobId($handle->getId()));
        } catch (JobNotFoundException) {
            // 任务已不存在（消费完成被删除 / 超出保留窗口）
            return null;
        }

        return new TaskStat(
            id: $handle->getId(),
            tube: (string) $stats->tube,
            state: $stats->state->value,
            priority: $stats->priority,
            ttr: $stats->timeToRelease,
            releases: $stats->releases,
            reserves: $stats->reserves,
            timeouts: $stats->timeouts,
            buries: $stats->buries,
            kicks: $stats->kicks,
        );
    }

    protected function finishResult(TaskEvent $event, mixed $result): void
    {
        // beanstalkd 无结果回传通道：结果只记录日志（对照 swoole 的 server->finish()）
        $this->logger?->debug(static::TAG.'task {taskId} finished', ['taskId' => $event->getTaskId(), 'result' => $result]);
    }

    /**
     * 处置单个已 reserve 的任务：成功 delete；RetryException 按
     * releases 原生计数决定 release / bury；其他失败 bury.
     *
     * @return bool 任务是否被成功处理（成功 delete 才计 true）
     */
    private function processJob(Pheanstalk $pheanstalk, BeanstalkJob $job): bool
    {
        $task = @unserialize($job->getData(), ['allowed_classes' => true]);
        if (!$task instanceof TaskInterface) {
            // 毒 payload：bury 保留现场（对照文件驱动的失败队列文件）
            $this->logger?->error(static::TAG.'failed to unserialize job {jobId}, buried', ['jobId' => $job->getId()]);
            $pheanstalk->bury($job);

            return false;
        }
        $event = new TaskEvent((int) $job->getId(), 0, $task);
        try {
            $this->dispatchEvent($event);
            $pheanstalk->delete($job);

            return true;
        } catch (RetryException $e) {
            $stats = $pheanstalk->statsJob($job);
            if ($stats->releases > $e->getMaxRetries()) {
                // 重试超限（releases > maxRetries 才 bury，对齐 job-queue 现网
                // 语义：maxRetries=N 总运行 N+2 次）：毒任务兜底，需人工 kick
                $this->logger?->error(static::TAG.'stop retrying job {jobId} after {releases} release(s), buried: {message}', [
                    'jobId' => $job->getId(),
                    'releases' => $stats->releases,
                    'message' => $e->getMessage(),
                ]);
                $pheanstalk->bury($job);
            } else {
                $this->logger?->warning(static::TAG.'retry job {jobId} (release {releases}/{max}, delay {delay}s)', [
                    'jobId' => $job->getId(),
                    'releases' => $stats->releases + 1,
                    'max' => $e->getMaxRetries(),
                    'delay' => $e->getDelay(),
                ]);
                // 保持原优先级重投（release 退避 delay）
                $pheanstalk->release($job, $stats->priority, $e->getDelay());
            }

            return false;
        } catch (\Throwable $e) {
            // 未声明重试的处理失败：毒任务兜底，bury
            $this->logger?->error(static::TAG.'job {jobId} failed, buried: {message}', [
                'jobId' => $job->getId(),
                'message' => $e->getMessage(),
                'exception' => get_class($e),
            ]);
            $pheanstalk->bury($job);

            return false;
        }
    }

    /**
     * reserve 一条任务；超时无任务返回 null（DEADLINE_SOON 视同超时——
     * 快到期的 job 由 TTR 到期自动 release，本轮让出）.
     */
    private function reserve(Pheanstalk $pheanstalk): ?BeanstalkJob
    {
        try {
            return $pheanstalk->reserveWithTimeout(self::RESERVE_TIMEOUT);
        } catch (DeadlineSoonException) {
            return null;
        }
    }

    private function getPheanstalk(): Pheanstalk
    {
        return $this->pheanstalk ??= Pheanstalk::create($this->host, $this->port, new Timeout(self::CONNECT_TIMEOUT_SECONDS));
    }

    /**
     * 消费端初始化：watch 本驱动的 tube（幂等，仅首次连接时执行）.
     *
     * pheanstalk 新连接默认 watch `default` tube——驱动 tube 非 default
     * 时必须 ignore，否则会串消费其他 tube 的任务（tube 隔离破坏）.
     */
    private function watchTube(): Pheanstalk
    {
        $pheanstalk = $this->getPheanstalk();
        if (!$this->tubeWatched) {
            $pheanstalk->watch(new TubeName($this->tube));
            if (PutOptions::DEFAULT_TUBE !== $this->tube) {
                $pheanstalk->ignore(new TubeName(PutOptions::DEFAULT_TUBE));
            }
            $this->tubeWatched = true;
        }

        return $pheanstalk;
    }
}
