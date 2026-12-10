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

namespace kuiper\task\beanstalk;

use kuiper\task\AbstractQueue;
use kuiper\task\AbstractTask;
use kuiper\task\ConsumerInterface;
use kuiper\task\event\TaskFailedEvent;
use kuiper\task\event\TaskProcessedEvent;
use kuiper\task\exception\RetryException;
use kuiper\task\PutOptions;
use kuiper\task\QueueStatInterface;
use kuiper\task\TaskCapabilities;
use kuiper\task\TaskEvent;
use kuiper\task\TaskHandle;
use kuiper\task\TaskInterface;
use kuiper\task\TaskStat;
use kuiper\task\telemetry\TaskTelemetry;
use Pheanstalk\Exception\ConnectionException;
use Pheanstalk\Exception\DeadlineSoonException;
use Pheanstalk\Exception\JobNotFoundException;
use Pheanstalk\Exception\ServerException;
use Pheanstalk\Pheanstalk;
use Pheanstalk\SocketFactory;
use Pheanstalk\Values\Job as BeanstalkJob;
use Pheanstalk\Values\JobId;
use Pheanstalk\Values\JobStats;
use Pheanstalk\Values\SocketImplementation;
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
 * 多实例 stat 路由（{@see JobIdCodec}）：beanstalkd job id 是每实例
 * 独立自增数字，跨实例不唯一——裸数字 id 逐实例 statsJob 会静默查到
 * 其他实例上同 id 的别的任务。put 成功后 TaskHandle id 编码为
 * `e{端点hash}:{jobId}:{payload摘要}`：stat 解析前缀直达投递实例，
 * peek job body 比对摘要验证身份后才返回状态；同 id job 身份不匹配
 * 或查无 → 返回 null（宁可 null 不可错值），绝不降级扫描其他实例
 * （其他实例的同 id 是别人的任务）。前缀端点已缩容 / 不可达时降级
 * 为候选扫描 + 逐个 peek 校验。无前缀的裸数字 id（旧版本签发的
 * handle）走兼容路径：单实例部署保持旧扫描行为（无撞号风险）；
 * 多实例下进程内没有该 id 的投递记录（跨进程 / 进程重启）时无法
 * 验证身份，返回 null。
 *
 * 多端点故障转移（自 job-queue 平移，构造器扩展——接口不变）：
 *  - 单端点构造（host/port/tube）保持兼容；静态工厂
 *    {@see self::create()} 接受端点数组（主端点在前）；
 *  - put 逐候选投递：连接失败与基础设施类错误（ioerror/out_of_memory，
 *    见 {@see InfrastructureError}）切换下一候选并进入 5s 冷却表；
 *    全部候选冷却时仍尝试（熔断不挡投递）；确定性错误（JOB_TOO_BIG
 *    等）直接抛给业务方；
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
     * 进程内 payload 摘要映射容量上限（兼容路径身份校验用；超限按
     * FIFO 淘汰最旧记录——stat 是诊断查询，淘汰不影响正确性）.
     */
    private const PAYLOAD_HASH_MAP_LIMIT = 1024;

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
     * 各 tube 最近一次成功投递的端点（兼容路径扫描的优先实例——
     * 进程内存；新格式 handle 走 {@see JobIdCodec} 前缀路由，不依赖它）.
     *
     * @var array<string, array{host: string, port: int}>
     */
    private array $lastEndpoints = [];

    /**
     * 本进程投递记录：beanstalkd 数字 jobId => payload 摘要（兼容路径
     * peek 身份校验用——跨进程 / 重启后记录不存在，裸数字 handle 无法
     * 验证身份时返回 null 而不是可疑命中）.
     *
     * @var array<string, string>
     */
    private array $putPayloadHashes = [];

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
        $serialized = serialize($task);
        // 逐候选端点投递：只有连接失败与基础设施类错误才切换实例；
        // 确定性错误（JOB_TOO_BIG 等）直接抛出，不做无谓的故障转移
        foreach ($this->candidateEndpoints() as $endpoint) {
            try {
                $pheanstalk = $this->getConnection($endpoint['host'], $endpoint['port'], $tube);
                $pheanstalk->useTube(new TubeName($tube));
                $jobId = $pheanstalk->put(
                    $serialized,
                    $options->priority ?? self::DEFAULT_PRIORITY,
                    $options->delay,
                    $options->ttr ?? self::DEFAULT_TTR,
                );
                $this->markEndpointHealthy($endpoint);
                $this->lastEndpoints[$tube] = $endpoint;
                // 可路由 id：记录实际投递实例（端点 hash）与 payload 摘要，
                // stat 直达实例并验证 job 身份（多实例下裸数字 id 跨实例
                // 不唯一，逐实例 statsJob 会查到同 id 的别的任务）
                $payloadHash = JobIdCodec::payloadHash($serialized);
                if (\count($this->putPayloadHashes) >= self::PAYLOAD_HASH_MAP_LIMIT) {
                    // 只淘汰最旧一条：array_shift 会把全部整数键（job id 隐式
                    // 转成 int 键）重新编号，存量记录按 id 查不到 → 兼容路径
                    // 身份校验失效（多端点恒 null、单端点退化为不校验）
                    $oldest = array_key_first($this->putPayloadHashes);
                    if (null !== $oldest) {
                        unset($this->putPayloadHashes[$oldest]);
                    }
                }
                $this->putPayloadHashes[(string) $jobId->getId()] = $payloadHash;
                $this->telemetry?->endPublish($publishSpan, null);

                return new TaskHandle(JobIdCodec::encode(JobIdCodec::endpointHash($endpoint['host'], $endpoint['port']), $jobId->getId(), $payloadHash));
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
        // 本次调用内发生过租约丢失的 job：慢环境（单次处理耗时 > TTR）里
        // 服务端会把 TTR 到期的 job 放回 ready，本连接下一轮 reserve 立即
        // 再拿到它 → 处理器再超时（或 job 再被其他消费者抢走）→ delete
        // 永远 NOT_FOUND → consume 内无限循环（活锁）。CI 2 核容器环境
        // 实测挂死（unit 套件停在该测试后零输出直到被 cancel）；快机上
        // 服务端对「剩余 TTR < 1s 的 reserved job」回 DEADLINE_SOON 恰好
        // 兜底，掩盖了缺陷。再次拿到已丢失租约的 job 时 release 交还
        // 队列并退出本轮——at-least-once 语义不变（job 仍在队列中），
        // 防活锁。
        $leaseLostJobIds = [];
        while (null === $shouldStop || !$shouldStop()) {
            $job = $this->reserve($pheanstalk);
            if (null === $job) {
                // reserve 超时无任务：返回控制权给轮询循环（task-worker 命令）
                break;
            }
            if (isset($leaseLostJobIds[$job->getId()])) {
                $this->logger?->warning(static::TAG.'repeatedly reserved job {jobId} whose lease was already lost (processing exceeds TTR?), release and yield this consume round to avoid livelock', ['jobId' => $job->getId()]);
                $this->releaseJob($pheanstalk, $job, 1024, 0);

                break;
            }
            if ($this->processJob($pheanstalk, $job, $leaseLostJobIds)) {
                ++$processed;
            }
        }

        return $processed;
    }

    public function stat(TaskHandle $handle): ?TaskStat
    {
        $parsed = JobIdCodec::parse($handle->getId());
        if (null !== $parsed) {
            // 新格式 handle：解析前缀直达投递实例，peek 验证身份后返回
            return $this->statRouted($parsed, $handle);
        }

        // 无前缀裸数字 id（旧版本签发的 handle）：兼容路径
        return $this->statLegacy($handle);
    }

    /**
     * 前缀路由 stat：直达编码端点查同 id job，peek 比对 payload 摘要
     * 验证身份（不允许静默返回未验证身份的同 id 任务状态）.
     *
     * 直达实例查无 job（已消费删除）或身份不匹配 → 返回 null 且**不
     * 降级扫描**——其他实例的同 id 是别人的任务，扫描只会引入撞号.
     * 前缀端点已缩容 / 不可达 → 降级候选扫描 + 逐个 peek 校验.
     */
    private function statRouted(RoutedJobId $parsed, TaskHandle $handle): ?TaskStat
    {
        $endpoint = $this->findEndpointByHash($parsed->endpointHash);
        if (null === $endpoint) {
            // 缩容场景：前缀指向的端点不在当前端点表——降级扫描 + 校验
            $this->logger?->debug(static::TAG.'stat handle {id} routes to unknown endpoint (scaled in?), falling back to verified scan', ['id' => $handle->getId()]);
            $stat = $this->scanVerified($handle, $parsed->jobId, $parsed->payloadHash);
            if (null === $stat) {
                $this->logger?->debug(static::TAG.'stat handle {id}: routed endpoint gone, no verified candidate matched', ['id' => $handle->getId()]);
            }

            return $stat;
        }

        try {
            $pheanstalk = $this->getConnection($endpoint['host'], $endpoint['port'], $this->tube);
            $job = $pheanstalk->peek(new JobId($parsed->jobId));
        } catch (JobNotFoundException) {
            // 直达实例查无此 job：任务已消费删除。同 id 在其他实例上是
            // 别人的任务——宁可 null 不可错值，不扫描
            $this->logger?->debug(static::TAG.'stat handle {id}: job {jobId} not found on routed endpoint', ['id' => $handle->getId(), 'jobId' => $parsed->jobId]);

            return null;
        } catch (ConnectionException) {
            // 路由实例不可达：降级其余候选（逐个 peek 校验身份）
            $this->logger?->debug(static::TAG.'stat handle {id}: routed endpoint unreachable, falling back to verified scan', ['id' => $handle->getId()]);

            return $this->scanVerified($handle, $parsed->jobId, $parsed->payloadHash);
        }

        if (!self::payloadMatches($job, $parsed->payloadHash)) {
            // 同实例 job id 复用（如无 binlog 重启后 id 归零重发）：身份
            // 不匹配——查到的同 id job 不是本任务，返回 null
            $this->logger?->warning(static::TAG.'stat handle {id}: job {jobId} payload fingerprint mismatch (reused job id?), returning null', ['id' => $handle->getId(), 'jobId' => $parsed->jobId]);

            return null;
        }

        return $this->buildStat($pheanstalk, $handle, $job);
    }

    /**
     * 兼容路径（裸数字 handle）：进程内有本 id 的投递记录时走校验扫描；
     * 无记录时——单实例部署保持旧扫描行为（无跨实例撞号风险），多实例
     * 部署无法验证同 id 任务身份（跨进程 / 重启后记录不存在），返回
     * null（宁可 null 不可错值——旧行为在多实例下就是撞号错值）.
     */
    private function statLegacy(TaskHandle $handle): ?TaskStat
    {
        $payloadHash = $this->putPayloadHashes[$handle->getId()] ?? null;
        if (null === $payloadHash) {
            if (1 === \count($this->endpoints)) {
                // 单实例：无跨实例撞号，保持旧扫描行为（老 handle 兼容）
                return $this->scanUnverified($handle);
            }
            $this->logger?->debug(static::TAG.'stat handle {id}: bare numeric id without in-process put record (cross-process legacy handle?), cannot verify job identity, returning null', ['id' => $handle->getId()]);

            return null;
        }

        return $this->scanVerified($handle, $handle->getId(), $payloadHash);
    }

    /**
     * 候选扫描 + peek 身份校验：对每个候选端点 peek 同 id job，payload
     * 摘要匹配才返回其状态（同 id 撞号的别的任务会被跳过）.
     */
    private function scanVerified(TaskHandle $handle, string $jobId, string $payloadHash): ?TaskStat
    {
        foreach ($this->statCandidates() as $endpoint) {
            try {
                $pheanstalk = $this->getConnection($endpoint['host'], $endpoint['port'], $this->tube);
                $job = $pheanstalk->peek(new JobId($jobId));
            } catch (JobNotFoundException) {
                continue;
            } catch (ConnectionException) {
                continue;
            }
            if (!self::payloadMatches($job, $payloadHash)) {
                // 同 id 的别的任务（跨实例撞号）：跳过
                $this->logger?->debug(static::TAG.'stat handle {id}: same-id job {jobId} on {endpoint} has different payload, skipped', [
                    'id' => $handle->getId(),
                    'jobId' => $jobId,
                    'endpoint' => $endpoint['host'].':'.$endpoint['port'],
                ]);
                continue;
            }

            return $this->buildStat($pheanstalk, $handle, $job);
        }

        return null;
    }

    /**
     * 旧扫描路径（单实例裸数字 handle 兼容）：与旧版本行为一致——
     * statsJob 命中即返回，不 peek 校验（单实例无撞号风险）.
     */
    private function scanUnverified(TaskHandle $handle): ?TaskStat
    {
        foreach ($this->statCandidates() as $endpoint) {
            try {
                $pheanstalk = $this->getConnection($endpoint['host'], $endpoint['port'], $this->tube);
                $stats = $pheanstalk->statsJob(new JobId($handle->getId()));
            } catch (JobNotFoundException) {
                continue;
            } catch (ConnectionException) {
                continue;
            }

            return $this->mapStats($handle, $stats);
        }

        return null;
    }

    /**
     * peek 已验证身份后取状态快照（peek 与 stats 之间 job 可能被消费
     * 删除——竞态窗口按查无处理）.
     */
    private function buildStat(Pheanstalk $pheanstalk, TaskHandle $handle, BeanstalkJob $job): ?TaskStat
    {
        try {
            $stats = $pheanstalk->statsJob($job);
        } catch (JobNotFoundException) {
            return null;
        }

        return $this->mapStats($handle, $stats);
    }

    private function mapStats(TaskHandle $handle, JobStats $stats): TaskStat
    {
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

    private static function payloadMatches(BeanstalkJob $job, string $payloadHash): bool
    {
        return JobIdCodec::payloadHash($job->getData()) === $payloadHash;
    }

    /**
     * 按端点 hash 查当前端点表；不在表内（缩容）返回 null.
     *
     * @return array{host: string, port: int}|null
     */
    private function findEndpointByHash(string $endpointHash): ?array
    {
        foreach ($this->endpoints as $endpoint) {
            if (JobIdCodec::endpointHash($endpoint['host'], $endpoint['port']) === $endpointHash) {
                return $endpoint;
            }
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
     * 租约丢失（处理耗时 > TTR，服务端已把 job 放回 ready 且本连接不再
     * 持有 reserved 所有权）时，pheanstalk 对 delete / bury / release /
     * statsJob 一律抛 {@see JobNotFoundException}：成功路径视为本次结果
     * 作废（at-least-once，任务由其他消费者重跑），失败处置路径降级为
     * 仅记录——绝不冒泡出 consume()（否则 task-worker 崩溃循环）.
     *
     * @return bool 任务是否被成功处理（成功 delete 才计 true）
     */
    /**
     * @param array<int|string, true> $leaseLostJobIds
     */
    private function processJob(Pheanstalk $pheanstalk, BeanstalkJob $job, array &$leaseLostJobIds): bool
    {
        $task = @unserialize($job->getData(), ['allowed_classes' => true]);
        if (!$task instanceof TaskInterface) {
            // 毒 payload：bury 保留现场（对照文件驱动的失败队列文件）
            $this->logger?->error(static::TAG.'failed to unserialize job {jobId}, buried', ['jobId' => $job->getId()]);
            $this->buryJob($pheanstalk, $job);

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
            if (!$this->deleteJob($pheanstalk, $job)) {
                // 租约已丢失：本次处理结果作废（at-least-once），job 已回到
                // ready 由其他消费者重跑——不再走失败处置，也不计为已处理
                $leaseLostJobIds[$job->getId()] = true;
                $this->telemetry?->endProcess($span, null, 'lease-lost', microtime(true) - $startedAt, $this->tube);

                return false;
            }
            $this->telemetry?->endProcess($span, null, 'ok', microtime(true) - $startedAt, $this->tube);
            $this->dispatchConsumerEvent(new TaskProcessedEvent($task, self::DRIVER_NAME, (string) $job->getId()));

            return true;
        } catch (RetryException $e) {
            $stats = $this->statsJobOrNull($pheanstalk, $job);
            if (null === $stats) {
                // 租约已丢失：计数不可读，重试/埋葬处置作废（仅记录，不冒泡）
                $leaseLostJobIds[$job->getId()] = true;
                $this->telemetry?->endProcess($span, $e, 'lease-lost', microtime(true) - $startedAt, $this->tube);

                return false;
            }
            if ($stats->releases > $e->getMaxRetries()) {
                // 重试超限（releases > maxRetries 才 bury，对齐 job-queue 现网
                // 语义：maxRetries=N 总运行 N+2 次）：毒任务兜底，需人工 kick
                $this->logger?->error(static::TAG.'stop retrying job {jobId} after {releases} release(s), buried: {message}', [
                    'jobId' => $job->getId(),
                    'releases' => $stats->releases,
                    'message' => $e->getMessage(),
                ]);
                $this->buryJob($pheanstalk, $job);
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
                $this->releaseJob($pheanstalk, $job, $stats->priority, $e->getDelay());
                $this->telemetry?->endProcess($span, $e, 'retried', microtime(true) - $startedAt, $this->tube);
                $this->dispatchConsumerEvent(new TaskFailedEvent($task, self::DRIVER_NAME, (string) $job->getId(), $e, TaskFailedEvent::DISPOSITION_RETRY));
            }

            return false;
        } catch (\Throwable $e) {
            // 未声明重试的处理失败：failRetry 开启时按 releases 判定
            // release（指数退避，照 job-queue FailStrategy RETRY——临时性
            // 故障保证至少运行一次）；关闭（默认）或超限时 bury 毒任务兜底
            if (null !== $this->failRetry) {
                $stats = $this->statsJobOrNull($pheanstalk, $job);
                if (null === $stats) {
                    // 租约已丢失：处置作废（仅记录，不冒泡）
                    $leaseLostJobIds[$job->getId()] = true;
                    $this->telemetry?->endProcess($span, $e, 'lease-lost', microtime(true) - $startedAt, $this->tube);

                    return false;
                }
                if ($stats->releases <= $this->failRetry->maxRetries) {
                    $delay = $this->failRetry->backoffDelay($stats->releases);
                    $this->logger?->warning(static::TAG.'job {jobId} failed, schedule retry (release {releases}/{max}, delay {delay}s): {message}', [
                        'jobId' => $job->getId(),
                        'releases' => $stats->releases + 1,
                        'max' => $this->failRetry->maxRetries,
                        'delay' => $delay,
                        'message' => $e->getMessage(),
                    ]);
                    $this->releaseJob($pheanstalk, $job, $stats->priority, $delay);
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
            $this->buryJob($pheanstalk, $job);
            $this->telemetry?->endProcess($span, $e, 'buried', microtime(true) - $startedAt, $this->tube);
            $this->dispatchConsumerEvent(new TaskFailedEvent($task, self::DRIVER_NAME, (string) $job->getId(), $e, TaskFailedEvent::DISPOSITION_BURIED));

            return false;
        }
    }

    /**
     * delete 成功路径：job 已不存在（租约丢失被服务端放回 ready 后又被
     * 其他消费者取走删除）时返回 false.
     */
    private function deleteJob(Pheanstalk $pheanstalk, BeanstalkJob $job): bool
    {
        try {
            $pheanstalk->delete($job);
        } catch (JobNotFoundException $e) {
            $this->logLeaseLost($job, 'delete', $e);

            return false;
        }

        return true;
    }

    /**
     * bury 失败处置：job 已不存在时降级为仅记录，不冒泡.
     */
    private function buryJob(Pheanstalk $pheanstalk, BeanstalkJob $job): bool
    {
        try {
            $pheanstalk->bury($job);
        } catch (JobNotFoundException $e) {
            $this->logLeaseLost($job, 'bury', $e);

            return false;
        }

        return true;
    }

    /**
     * release 重试处置：job 已不存在时降级为仅记录，不冒泡.
     */
    private function releaseJob(Pheanstalk $pheanstalk, BeanstalkJob $job, int $priority, int $delay): bool
    {
        try {
            $pheanstalk->release($job, $priority, $delay);
        } catch (JobNotFoundException $e) {
            $this->logLeaseLost($job, 'release', $e);

            return false;
        }

        return true;
    }

    /**
     * 重试判定用的计数快照：job 已不存在时返回 null（租约丢失）.
     */
    private function statsJobOrNull(Pheanstalk $pheanstalk, BeanstalkJob $job): ?JobStats
    {
        try {
            return $pheanstalk->statsJob($job);
        } catch (JobNotFoundException $e) {
            $this->logLeaseLost($job, 'statsJob', $e);

            return null;
        }
    }

    /**
     * 租约丢失（处理耗时 > TTR，服务端已把 job 放回 ready 并 timeouts+1，
     * 本连接不再持有 reserved 所有权）的统一记录.
     */
    private function logLeaseLost(BeanstalkJob $job, string $action, JobNotFoundException $e): void
    {
        $this->logger?->warning(static::TAG.'lease lost for job {jobId} (TTR expired, job no longer reserved by this connection), {action} skipped: disposition discarded (at-least-once, job re-run by another consumer)', [
            'jobId' => $job->getId(),
            'action' => $action,
            'exception' => $e,
        ]);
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

        // 显式选 stream socket 实现：Pheanstalk 5.1.0 的默认探测在有
        // ext-sockets 时走 SocketSocket，其 getLine() 用
        // socket_read(..., PHP_NORMAL_READ) 逐字节读
        // （vendor/pda/pheanstalk v5.1.0 src/Socket/SocketSocket.php:96-109），
        // 而 PHP ext-sockets 对该模式在 EAGAIN/EWOULDBLOCK（SO_RCVTIMEO
        // 到期）时无限重试、无视超时——服务端无响应（CI 慢机上 beanstalkd
        // 容器与消费进程抢核迟迟不调度、网络抖动、docker 端口映射异常）
        // 时连接永久阻塞，10s 的 receiveTimeout 完全失效（SIGSTOP
        // beanstalkd + strace 实测：recvfrom 连续 EAGAIN 无限循环）。
        // StreamSocket 走 stream_set_timeout，fgets 超时返回 false →
        // 抛 ConnectionException，读操作有界。
        return $this->connections[$key] ??= Pheanstalk::createWithFactory(new SocketFactory(
            $host,
            $port,
            SocketImplementation::STREAM,
            new Timeout(self::CONNECT_TIMEOUT_SECONDS),
        ));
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
