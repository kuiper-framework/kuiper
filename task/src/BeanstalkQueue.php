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

use kuiper\task\beanstalk\FailRetry;
use kuiper\task\beanstalk\InfrastructureError;
use kuiper\task\event\TaskFailedEvent;
use kuiper\task\event\TaskProcessedEvent;
use kuiper\task\exception\RetryException;
use kuiper\task\telemetry\TaskTelemetry;
use Pheanstalk\Exception\ConnectionException;
use Pheanstalk\Exception\DeadlineSoonException;
use Pheanstalk\Exception\JobNotFoundException;
use Pheanstalk\Exception\ServerException;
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
 *  - 未声明重试的处理失败 → 默认 bury（毒任务兜底，需人工 kick）；
 *    配置 {@see FailRetry}（构造器可选参数）后按 releases 判定
 *    release（指数退避）/ bury（照 job-queue FailStrategy RETRY——
 *    临时性故障场景保证任务至少运行一次）；
 *  - stat → stats-job 生命周期计数映射 {@see TaskStat}。
 *
 * 多端点故障转移（自 job-queue 平移，构造器扩展——接口不变）：
 *  - 单端点构造（host/port/tube）保持兼容；静态工厂
 *    {@see self::create()} 接受端点数组（主端点在前）；
 *  - put 逐候选投递：连接失败与基础设施类错误（ioerror/out_of_memory，
 *    见 {@see InfrastructureError}）切换下一候选并进入 5s 冷却表；
 *    全部候选冷却时仍尝试（熔断不挡投递）；确定性错误（JOB_TOO_BIG
 *    等）直接抛给业务方；
 *  - stat 优先查最近一次成功投递的实例（多实例下 job id 是每实例
 *    独立编号），实例不可达时降级查其余候选，全部查无返回 null；
 *  - consume 固定主端点（故障转移是投递端语义；消费端多端点扩缩容
 *    由消费编排组件每槽位独立驱动实例承接，见 consumer/）.
 *
 * 连接策略：惰性连接按 端点+tube 缓存；连接类异常在 put 内部吸收
 * （故障转移），consume 端直接向上传播（中断 task-worker 进程由
 * 容器重启接管）.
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

    /**
     * 故障转移候选端点（主端点在前，已去重）.
     *
     * @var array<int, array{host: string, port: int}>
     */
    private readonly array $endpoints;

    /**
     * 实例健康状态（key host:port => ['until' => 冷却截止时间 microtime]）：
     * 连接失败/基础设施错误后冷却 5s，期间候选循环跳过该实例.
     *
     * @var array<string, array{until: float}>
     */
    private array $endpointHealth = [];

    /**
     * 各 tube 最近一次成功投递的端点（stat 优先查询它——多实例下
     * job id 是每实例独立编号，随机选实例大概率查不到）.
     *
     * @var array<string, array{host: string, port: int}>
     */
    private array $lastEndpoints = [];

    /**
     * 连接缓存（key host:port:tube）.
     *
     * @var array<string, Pheanstalk>
     */
    private array $connections = [];

    private bool $tubeWatched = false;

    /**
     * @param array<int, array{host: string, port: int}> $failoverEndpoints 故障转移候选（不含主端点）；
     *                                                                      多端点配置推荐用 {@see self::create()} 静态工厂
     */
    public function __construct(
        string $host,
        int $port = 11300,
        private readonly string $tube = PutOptions::DEFAULT_TUBE,
        array $failoverEndpoints = [],
        private readonly int $failureCooldown = 5,
        private readonly ?FailRetry $failRetry = null,
        private readonly ?TaskTelemetry $telemetry = null,
    ) {
        $this->setLogger(new NullLogger());
        $this->endpoints = self::normalizeEndpoints([['host' => $host, 'port' => $port], ...$failoverEndpoints]);
    }

    /**
     * 多端点构造：$endpoints[0] 为主端点，其余为故障转移候选.
     *
     * @param array<int, array{host: string, port: int}> $endpoints 端点列表（至少一个）
     */
    public static function create(array $endpoints, string $tube = PutOptions::DEFAULT_TUBE, int $failureCooldown = 5, ?FailRetry $failRetry = null, ?TaskTelemetry $telemetry = null): self
    {
        $normalized = self::normalizeEndpoints($endpoints);
        if ([] === $normalized) {
            throw new \InvalidArgumentException('BeanstalkQueue::create() requires at least one endpoint');
        }

        return new self($normalized[0]['host'], $normalized[0]['port'], $tube, \array_slice($normalized, 1), $failureCooldown, $failRetry, $telemetry);
    }

    /**
     * 端点归一化：类型收窄、去重、无效端点 fail-fast（构造期暴露配置错误）.
     *
     * @param array<int, mixed> $endpoints
     *
     * @return array<int, array{host: string, port: int}>
     */
    private static function normalizeEndpoints(array $endpoints): array
    {
        $normalized = [];
        $seen = [];
        foreach ($endpoints as $endpoint) {
            $host = '';
            $port = 0;
            if (\is_array($endpoint)) {
                if (isset($endpoint['host']) && \is_scalar($endpoint['host'])) {
                    $host = (string) $endpoint['host'];
                }
                if (isset($endpoint['port']) && \is_scalar($endpoint['port'])) {
                    $port = (int) $endpoint['port'];
                }
            }
            if ('' === $host || $port <= 0) {
                throw new \InvalidArgumentException('Invalid beanstalk endpoint: '.json_encode($endpoint));
            }
            $key = $host.':'.$port;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $normalized[] = ['host' => $host, 'port' => $port];
        }

        return $normalized;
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
        // otel 投递端 span（未装配埋点时 null 零开销）：traceparent 注入
        // AbstractTask 槽位，serialize 随任务对象跨进程携带
        [$publishSpan, $traceparent] = null !== $this->telemetry
            ? $this->telemetry->startPublish($tube, get_class($task))
            : [null, null];
        if ($task instanceof AbstractTask && null !== $traceparent) {
            $task->setTraceContext($traceparent);
        }
        $lastError = null;
        // 逐候选端点投递：只有连接失败与基础设施类错误才切换实例；
        // 确定性错误（JOB_TOO_BIG 等）直接抛出，不做无谓的故障转移
        foreach ($this->candidateEndpoints() as $endpoint) {
            try {
                $pheanstalk = $this->getConnection($endpoint['host'], $endpoint['port'], $tube);
                $pheanstalk->useTube(new TubeName($tube));
                $jobId = $pheanstalk->put(
                    serialize($task),
                    $options->priority ?? self::DEFAULT_PRIORITY,
                    $options->delay,
                    $options->ttr ?? self::DEFAULT_TTR,
                );
                $this->markEndpointHealthy($endpoint);
                $this->lastEndpoints[$tube] = $endpoint;
                $this->telemetry?->endPublish($publishSpan, null);

                return new TaskHandle($jobId->getId());
            } catch (ConnectionException $e) {
                $lastError = $e;
                $this->handleEndpointFailure($endpoint, $tube, $e);
            } catch (ServerException $e) {
                if (!InfrastructureError::isInfrastructure($e)) {
                    // 确定性错误与实例健康无关，直接抛给业务方
                    $this->telemetry?->endPublish($publishSpan, $e);
                    throw $e;
                }
                $lastError = $e;
                $this->handleEndpointFailure($endpoint, $tube, $e);
            }
        }

        // 全部候选尝试失败（冷却表不挡最后的尝试）：把最后一个错误抛给调用方
        $this->logger?->error(static::TAG.'all beanstalk endpoints unavailable', ['exception' => $lastError]);
        $this->telemetry?->endPublish($publishSpan, $lastError);

        throw $lastError ?? new \RuntimeException('No beanstalk endpoint available');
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
        // 多实例下 job id 是每实例独立编号：优先查最近一次成功投递的
        // 实例，再回落其余候选；单实例（旧构造形态）行为不变
        foreach ($this->statCandidates() as $endpoint) {
            try {
                $stats = $this->getConnection($endpoint['host'], $endpoint['port'], $this->tube)
                    ->statsJob(new JobId($handle->getId()));
            } catch (JobNotFoundException) {
                // 不在该实例（已消费删除 / 在其他实例）：查下一候选
                continue;
            } catch (ConnectionException) {
                // 实例不可达：stat 是诊断查询，降级查下一候选而不是抛
                continue;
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

        return null;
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
        // otel 消费端 span（未装配埋点时 null 零开销）：从任务 traceContext
        // 槽位提取投递端 traceparent，接续同一条跨进程 trace
        $traceparent = $task instanceof AbstractTask ? $task->getTraceContext() : null;
        $endpoint = $this->endpoints[0];
        $span = $this->telemetry?->startProcess($this->tube, get_class($task), (string) $job->getId(), $traceparent, $endpoint['host'].':'.$endpoint['port']);
        $startedAt = microtime(true);
        try {
            $this->dispatchEvent($event);
            $pheanstalk->delete($job);
            $this->telemetry?->endProcess($span, null, 'ok', microtime(true) - $startedAt, $this->tube);
            $this->dispatchConsumerEvent(new TaskProcessedEvent($task, self::DRIVER_NAME, (string) $job->getId()));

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
                $this->telemetry?->endProcess($span, $e, 'buried', microtime(true) - $startedAt, $this->tube);
                $this->dispatchConsumerEvent(new TaskFailedEvent($task, self::DRIVER_NAME, (string) $job->getId(), $e, TaskFailedEvent::DISPOSITION_BURIED));
            } else {
                $this->logger?->warning(static::TAG.'retry job {jobId} (release {releases}/{max}, delay {delay}s)', [
                    'jobId' => $job->getId(),
                    'releases' => $stats->releases + 1,
                    'max' => $e->getMaxRetries(),
                    'delay' => $e->getDelay(),
                ]);
                // 保持原优先级重投（release 退避 delay）
                $pheanstalk->release($job, $stats->priority, $e->getDelay());
                $this->telemetry?->endProcess($span, $e, 'retried', microtime(true) - $startedAt, $this->tube);
                $this->dispatchConsumerEvent(new TaskFailedEvent($task, self::DRIVER_NAME, (string) $job->getId(), $e, TaskFailedEvent::DISPOSITION_RETRY));
            }

            return false;
        } catch (\Throwable $e) {
            // 未声明重试的处理失败：failRetry 开启时按 releases 判定
            // release（指数退避，照 job-queue FailStrategy RETRY——临时性
            // 故障保证至少运行一次）；关闭（默认）或超限时 bury 毒任务兜底
            if (null !== $this->failRetry) {
                $stats = $pheanstalk->statsJob($job);
                if ($stats->releases <= $this->failRetry->maxRetries) {
                    $delay = $this->failRetry->backoffDelay($stats->releases);
                    $this->logger?->warning(static::TAG.'job {jobId} failed, schedule retry (release {releases}/{max}, delay {delay}s): {message}', [
                        'jobId' => $job->getId(),
                        'releases' => $stats->releases + 1,
                        'max' => $this->failRetry->maxRetries,
                        'delay' => $delay,
                        'message' => $e->getMessage(),
                    ]);
                    $pheanstalk->release($job, $stats->priority, $delay);
                    $this->telemetry?->endProcess($span, $e, 'retried', microtime(true) - $startedAt, $this->tube);
                    $this->dispatchConsumerEvent(new TaskFailedEvent($task, self::DRIVER_NAME, (string) $job->getId(), $e, TaskFailedEvent::DISPOSITION_RETRY));

                    return false;
                }
            }
            $this->logger?->error(static::TAG.'job {jobId} failed, buried: {message}', [
                'jobId' => $job->getId(),
                'message' => $e->getMessage(),
                'exception' => get_class($e),
            ]);
            $pheanstalk->bury($job);
            $this->telemetry?->endProcess($span, $e, 'buried', microtime(true) - $startedAt, $this->tube);
            $this->dispatchConsumerEvent(new TaskFailedEvent($task, self::DRIVER_NAME, (string) $job->getId(), $e, TaskFailedEvent::DISPOSITION_BURIED));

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

    /**
     * 候选端点列表：主端点优先；处于冷却期的实例被跳过；
     * 全部实例都在冷却期时仍然尝试（避免熔断把投递彻底挡住）.
     *
     * @return array<int, array{host: string, port: int}>
     */
    private function candidateEndpoints(): array
    {
        $now = microtime(true);
        $available = [];
        foreach ($this->endpoints as $endpoint) {
            if (($this->endpointHealth[$endpoint['host'].':'.$endpoint['port']]['until'] ?? 0.0) <= $now) {
                $available[] = $endpoint;
            }
        }

        // 全部端点都在冷却期时仍然尝试（避免熔断把投递彻底挡住）
        return [] !== $available ? $available : $this->endpoints;
    }

    /**
     * stat 候选：最近一次成功投递的端点优先，其后是配置端点（去重）.
     *
     * @return array<int, array{host: string, port: int}>
     */
    private function statCandidates(): array
    {
        $candidates = [];
        $last = end($this->lastEndpoints);
        if (\is_array($last)) {
            $candidates[] = $last;
        }
        foreach ($this->endpoints as $endpoint) {
            foreach ($candidates as $candidate) {
                if ($candidate['host'] === $endpoint['host'] && $candidate['port'] === $endpoint['port']) {
                    continue 2;
                }
            }
            $candidates[] = $endpoint;
        }

        return $candidates;
    }

    /**
     * @param array{host: string, port: int} $endpoint
     */
    private function markEndpointHealthy(array $endpoint): void
    {
        unset($this->endpointHealth[$endpoint['host'].':'.$endpoint['port']]);
    }

    /**
     * @param array{host: string, port: int} $endpoint
     */
    private function handleEndpointFailure(array $endpoint, string $tube, \Throwable $error): void
    {
        $key = $endpoint['host'].':'.$endpoint['port'];
        $this->endpointHealth[$key] = ['until' => microtime(true) + $this->failureCooldown];
        $this->closeConnection($endpoint['host'], $endpoint['port'], $tube);
        $this->logger?->error(static::TAG.'put task failed on {endpoint}, failing over (cooldown {cooldown}s)', [
            'endpoint' => $key,
            'cooldown' => $this->failureCooldown,
            'exception' => $error,
        ]);
    }

    private function getConnection(string $host, int $port, string $tube): Pheanstalk
    {
        $key = $host.':'.$port.':'.$tube;

        return $this->connections[$key] ??= Pheanstalk::create($host, $port, new Timeout(self::CONNECT_TIMEOUT_SECONDS));
    }

    private function closeConnection(string $host, int $port, string $tube): void
    {
        $key = $host.':'.$port.':'.$tube;
        if (!isset($this->connections[$key])) {
            return;
        }
        try {
            $this->connections[$key]->disconnect();
        } catch (\Exception) {
            // pheanstalk 5.1 disconnect() 成功路径也会抛 LogicException（库 bug），忽略
        }
        unset($this->connections[$key]);
    }

    /**
     * 消费端初始化：watch 本驱动的 tube（幂等，仅首次连接时执行）.
     *
     * pheanstalk 新连接默认 watch `default` tube——驱动 tube 非 default
     * 时必须 ignore，否则会串消费其他 tube 的任务（tube 隔离破坏）.
     */
    private function watchTube(): Pheanstalk
    {
        // 消费固定主端点：多端点故障转移是投递端语义，消费端随端点集
        // 扩缩由消费编排组件每槽位独立驱动实例承接
        $endpoint = $this->endpoints[0];
        $pheanstalk = $this->getConnection($endpoint['host'], $endpoint['port'], $this->tube);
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
