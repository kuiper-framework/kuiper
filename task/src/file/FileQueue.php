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

namespace kuiper\task\file;

use kuiper\task\AbstractQueue;
use kuiper\task\AbstractTask;
use kuiper\task\ConsumerInterface;
use kuiper\task\event\TaskFailedEvent;
use kuiper\task\event\TaskProcessedEvent;
use kuiper\task\exception\RetryException;
use kuiper\task\PutOptions;
use kuiper\task\StoredTask;
use kuiper\task\TaskCapabilities;
use kuiper\task\TaskEvent;
use kuiper\task\TaskHandle;
use kuiper\task\TaskInterface;
use kuiper\task\telemetry\TaskTelemetry;
use Psr\Log\NullLogger;

/**
 * 任务队列（进程文件驱动）：语义对照 packagist-proxy 的 sync-daemon.
 *
 * HTTP worker 侧 {@see QueueInterface::put()} 把任务追加写入队列文件
 * （每行一个 base64(serialize(StoredTask))，FILE_APPEND + LOCK_EX 行级
 * 串行），立即返回；常驻消费进程（task-worker 命令）经
 * {@see ConsumerInterface::consume()} 以 rename 原子抢占整批任务后
 * 逐个分发.
 *
 * 队列协议（目录下三个文件）：
 *  - `queue.txt`：待处理任务，投递侧追加、消费侧整体抢占；
 *  - `queue.txt.processing`：已被某消费进程抢占、正在处理的批次；
 *  - `queue.txt.failed`：毒任务兜底的失败队列（每行可独立重放——
 *    把行拷回 queue.txt 即重新投递；失败原因见消费进程日志）.
 *
 * 语义要点：
 *  - 抢占：rename 是原子的，多消费进程并发时同一批文件只被一个进程抢到；
 *  - 去重：同批读取的任务行完全相同（serialize 后一致）时只处理一次
 *    （对齐 sync-daemon 对重复登记请求的去重）；
 *  - 优雅退出：$shouldStop 返回 true 时当前任务处理完后停止，
 *    批内剩余任务写回队列文件，不丢任务；
 *  - 崩溃恢复：批次处理完才删除 processing 文件，进程被 SIGKILL 留下的
 *    processing 残留会在下一轮消费开头回收（读回追加进队列重新投递）；
 *    单实例消费下回收语义精确，多实例并发回收可能重复投递——
 *    文件驱动建议单 task-worker 实例部署；
 *  - 延迟任务：put(delay) 记入 {@see StoredTask::$availableAt}，消费时
 *    未到期的行写回队列留待下轮（轮询粒度 = TASK_POLL_INTERVAL）；
 *  - 重试（消费框架层统一机制）：处理器抛 RetryException 时任务写回
 *    队列（{@see StoredTask::$attempts} 计数 + 退避 delay），attempts
 *    超过 maxRetries（attempts > maxRetries，与 beanstalkd 驱动的
 *    releases > maxRetries 判定对称）落入失败队列文件；
 *  - 毒任务兜底：未声明重试的处理失败与重试超限的任务都落入失败
 *    队列文件（对照 beanstalkd 驱动的 bury），批次继续.
 *
 * 与 swoole 驱动的语义差异（均为跨进程通道能力差异，接口不变）：
 *  - 仅 onFinish 之外的能力差异见 {@see capabilities()}（本驱动支持
 *    delay；priority/tube/ttr/stat/onFinish 不支持，对应选项非默认值
 *    时 put() 即抛 UnsupportedCapabilityException）；
 *  - put() 返回本进程内的投递序号句柄（swoole 的 taskId 由 server
 *    分配）；消费侧 TaskEvent 的 taskId 为消费序号、fromWorkerId 固定 0.
 */
class FileQueue extends AbstractQueue implements ConsumerInterface
{
    public const DRIVER_NAME = 'file';

    protected const TAG = '['.__CLASS__.'] ';

    private const QUEUE_FILE = 'queue.txt';

    private const PROCESSING_SUFFIX = '.processing';

    private const FAILED_SUFFIX = '.failed';

    /**
     * 行处置结果：成功处理.
     */
    private const LINE_PROCESSED = 1;

    /**
     * 行处置结果：延迟重投（delay 未到期 / retry 退避），写回队列.
     */
    private const LINE_DEFERRED = 2;

    /**
     * 行处置结果：毒任务，已落失败队列文件.
     */
    private const LINE_FAILED = 3;

    private ?string $queueFile = null;

    private ?string $processingFile = null;

    private ?string $failedFile = null;

    private int $putSequence = 0;

    private int $consumeSequence = 0;

    private readonly \Closure $clock;

    public function __construct(
        private readonly string $queuePath,
        ?\Closure $clock = null,
        private readonly ?TaskTelemetry $telemetry = null,
    ) {
        $this->setLogger(new NullLogger());
        // 时钟缝：delay / 退避的到期判断（测试注入固定时钟避免 sleep）
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function put(TaskInterface $task, ?PutOptions $options = null): TaskHandle
    {
        $options ??= new PutOptions();
        // 与 swoole 驱动一致：投递前先解析处理器，找不到立即失败而不是进队列后静默丢弃
        $this->getProcessor($task);
        // 能力错配 fail-fast（priority/tube/ttr/onFinish 非默认值即抛）
        $this->assertPutOptions($options);

        // otel 投递端 span（未装配埋点时 null 零开销）：traceparent 注入
        // AbstractTask 槽位，serialize 随信封跨进程携带（file 无 tube 概念，
        // destination 用默认占位名）
        [$publishSpan, $traceparent] = null !== $this->telemetry
            ? $this->telemetry->startPublish(PutOptions::DEFAULT_TUBE, get_class($task))
            : [null, null];
        if ($task instanceof AbstractTask && null !== $traceparent) {
            $task->setTraceContext($traceparent);
        }

        $this->ensureDirectory();
        $stored = new StoredTask($task, $options->delay > 0 ? ($this->clock)() + $options->delay : 0);
        try {
            $this->appendLine($stored);
        } catch (\Throwable $e) {
            $this->telemetry?->endPublish($publishSpan, $e);

            throw $e;
        }
        $this->telemetry?->endPublish($publishSpan, null);

        return new TaskHandle((string) ++$this->putSequence);
    }

    public function capabilities(): TaskCapabilities
    {
        return new TaskCapabilities(
            delay: true,
            priority: false,
            tube: false,
            ttr: false,
            stat: false,
            onFinish: false,
        );
    }

    public function consume(?callable $shouldStop = null): int
    {
        $this->reclaimAbandonedBatch();
        if (is_file($this->getProcessingFile())) {
            // 残留回收失败（如权限/IO 错误）：暂停消费——rename 抢占会
            // 覆盖 processing 文件，继续消费会把残留批次的任务覆盖丢失
            return 0;
        }
        if (!is_file($this->getQueueFile())) {
            return 0;
        }
        if (!@rename($this->getQueueFile(), $this->getProcessingFile())) {
            // 抢占失败多为并发竞争（另一消费进程刚抢走）或权限问题，
            // 下轮重试（行为对照 sync-daemon：告警不中断）
            $this->logger?->warning(static::TAG.'failed to claim task queue file '.$this->getQueueFile().', will retry next cycle');

            return 0;
        }

        $content = @file_get_contents($this->getProcessingFile());
        if (false === $content) {
            // 读取失败（低概率，如权限/IO 错误）不能丢任务——
            // 把 processing 文件 rename 回队列文件，下一轮重试
            $this->logger?->error(static::TAG.'failed to read claimed tasks from '.$this->getProcessingFile().', will retry next cycle');
            if (!@rename($this->getProcessingFile(), $this->getQueueFile())) {
                $this->logger?->error(static::TAG.'failed to restore '.$this->getProcessingFile().': pending tasks may be lost');
            }

            return 0;
        }

        $now = ($this->clock)();
        $lines = array_values(array_unique(array_filter(array_map('trim', explode("\n", $content)))));
        $processed = 0;
        $remaining = [];
        $deferred = [];
        foreach ($lines as $index => $line) {
            if (null !== $shouldStop && $shouldStop()) {
                // 优雅退出：当前任务已处理完，剩余任务写回队列（保留原始行）
                $remaining = \array_slice($lines, $index);
                break;
            }
            [$outcome, $writeBack] = $this->consumeLine($line, $now);
            if (self::LINE_PROCESSED === $outcome) {
                ++$processed;
            }
            if (null !== $writeBack) {
                // 未到期 / retry 退避的行：循环结束后统一写回（写回失败时
                // processing 文件保留，原行仍在其中，不会丢）
                $deferred[] = $writeBack;
            }
        }

        $writeBack = [...$deferred, ...$remaining];
        $batchCompleted = [] === $writeBack;
        if ([] !== $writeBack) {
            $batchCompleted = $this->appendRaw(implode("\n", $writeBack)."\n");
            if (!$batchCompleted) {
                $this->logger?->error(static::TAG.'failed to write back deferred/remaining tasks to '.$this->getQueueFile().': pending tasks may be lost');
            }
        }
        if ($batchCompleted) {
            // 写回失败时保留 processing 文件（下轮回收重投，重复优于丢失）
            @unlink($this->getProcessingFile());
        }

        return $processed;
    }

    protected function finishResult(TaskEvent $event, mixed $result): void
    {
        // 文件驱动无结果回传通道：结果只记录日志（对照 swoole 的 server->finish()）
        $this->logger?->debug(static::TAG.'task {taskId} finished', ['taskId' => $event->getTaskId(), 'result' => $result]);
    }

    /**
     * 消费一行任务：反序列化信封 → 未到期检查 → 包装 TaskEvent 走
     * 事件总线（应用可挂 TaskEvent 监听器前置拦截，与 swoole 驱动
     * 语义一致）→ 分发 → 按异常处置（重试 / 失败队列）.
     *
     * @return array{int, string|null} [处置结果（LINE_* 常量），写回队列的行或 null]
     */
    private function consumeLine(string $line, int $now): array
    {
        $stored = $this->unserializeStored($line);
        if (null === $stored) {
            // 毒行（base64/serialize 损坏或格式不符）：保留现场到失败文件
            $this->appendFailedLine($line);

            return [self::LINE_FAILED, null];
        }
        if (!$stored->isAvailableAt($now)) {
            return [self::LINE_DEFERRED, $line];
        }
        $taskId = ++$this->consumeSequence;
        $event = new TaskEvent($taskId, 0, $stored->task);
        // otel 消费端 span（未装配埋点时 null 零开销）：从任务 traceContext
        // 槽位提取投递端 traceparent，接续同一条跨进程 trace
        $traceparent = $stored->task instanceof AbstractTask ? $stored->task->getTraceContext() : null;
        $span = $this->telemetry?->startProcess(PutOptions::DEFAULT_TUBE, get_class($stored->task), (string) $taskId, $traceparent);
        $startedAt = microtime(true);
        try {
            $this->dispatchEvent($event);
            $this->telemetry?->endProcess($span, null, 'ok', microtime(true) - $startedAt, PutOptions::DEFAULT_TUBE);
            $this->dispatchConsumerEvent(new TaskProcessedEvent($stored->task, self::DRIVER_NAME, (string) $taskId));

            return [self::LINE_PROCESSED, null];
        } catch (RetryException $e) {
            $outcome = $stored->attempts > $e->getMaxRetries() ? 'failed-file' : 'retried';
            $result = $this->retryOrFail($stored, $line, $e, $taskId);
            $this->telemetry?->endProcess($span, $e, $outcome, microtime(true) - $startedAt, PutOptions::DEFAULT_TUBE);

            return $result;
        } catch (\Throwable $e) {
            // 未声明重试的处理失败：毒任务兜底，落失败队列文件
            $this->logger?->error(static::TAG.'task {taskId} failed, moved to failed queue: {message}', [
                'taskId' => $event->getTaskId(),
                'message' => $e->getMessage(),
                'exception' => get_class($e),
            ]);
            $this->appendFailedLine($line);
            $this->telemetry?->endProcess($span, $e, 'failed-file', microtime(true) - $startedAt, PutOptions::DEFAULT_TUBE);
            $this->dispatchConsumerEvent(new TaskFailedEvent($stored->task, self::DRIVER_NAME, (string) $taskId, $e, TaskFailedEvent::DISPOSITION_FAILED_FILE));

            return [self::LINE_FAILED, null];
        }
    }

    /**
     * RetryException 处置：未超限写回队列（计数 +1、按退避延迟重新
     * 到期），超限落失败队列文件（对照 beanstalkd 的 release / bury）.
     *
     * @return array{int, string|null}
     */
    private function retryOrFail(StoredTask $stored, string $line, RetryException $e, int $taskId): array
    {
        // attempts > maxRetries 才落失败文件（与 beanstalkd 驱动的
        // releases > maxRetries 对称）：maxRetries=N 时总运行 N+2 次
        if ($stored->attempts > $e->getMaxRetries()) {
            $this->logger?->error(static::TAG.'stop retrying task after {attempts} attempt(s), moved to failed queue: {message}', [
                'attempts' => $stored->attempts + 1,
                'message' => $e->getMessage(),
            ]);
            $this->appendFailedLine($line);
            $this->dispatchConsumerEvent(new TaskFailedEvent($stored->task, self::DRIVER_NAME, (string) $taskId, $e, TaskFailedEvent::DISPOSITION_FAILED_FILE));

            return [self::LINE_FAILED, null];
        }
        $retried = $stored->withRetry($e->getDelay(), ($this->clock)());
        $this->logger?->warning(static::TAG.'retry task (attempt {attempt}/{max}, delay {delay}s)', [
            'attempt' => $retried->attempts + 1,
            'max' => $e->getMaxRetries() + 1,
            'delay' => $e->getDelay(),
        ]);
        $this->dispatchConsumerEvent(new TaskFailedEvent($stored->task, self::DRIVER_NAME, (string) $taskId, $e, TaskFailedEvent::DISPOSITION_RETRY));

        return [self::LINE_DEFERRED, base64_encode(serialize($retried))];
    }

    /**
     * 回收崩溃残留：上一消费进程被 SIGKILL 时 processing 文件未及删除，
     * 读回内容追加进队列重新投递（单实例消费下 processing 存在必是残留）.
     */
    private function reclaimAbandonedBatch(): void
    {
        $processing = $this->getProcessingFile();
        if (!is_file($processing)) {
            return;
        }
        $content = @file_get_contents($processing);
        if (false === $content) {
            $this->logger?->error(static::TAG.'failed to read abandoned batch from '.$processing.', will retry next cycle');

            return;
        }
        $this->ensureDirectory();
        if (false === @file_put_contents($this->getQueueFile(), $content, FILE_APPEND | LOCK_EX)
            || !@unlink($processing)) {
            $this->logger?->error(static::TAG.'failed to reclaim abandoned batch '.$processing.', will retry next cycle');
        } else {
            $this->logger?->notice(static::TAG.'reclaimed abandoned task batch from '.$processing);
        }
    }

    private function unserializeStored(string $line): ?StoredTask
    {
        $stored = @unserialize((string) base64_decode($line, true), ['allowed_classes' => true]);
        if (!$stored instanceof StoredTask) {
            $this->logger?->error(static::TAG.'failed to unserialize task line, moved to failed queue');

            return null;
        }

        return $stored;
    }

    private function appendLine(StoredTask $stored): void
    {
        if (!$this->appendRaw(base64_encode(serialize($stored))."\n")) {
            throw new \RuntimeException('Failed to append task to '.$this->getQueueFile().': '.(error_get_last()['message'] ?? 'unknown error'));
        }
    }

    private function appendRaw(string $content): bool
    {
        $this->ensureDirectory();

        return false !== @file_put_contents($this->getQueueFile(), $content, FILE_APPEND | LOCK_EX);
    }

    private function appendFailedLine(string $line): void
    {
        $this->ensureDirectory();
        if (false === @file_put_contents($this->getFailedFile(), $line."\n", FILE_APPEND | LOCK_EX)) {
            $this->logger?->error(static::TAG.'failed to append task to '.$this->getFailedFile().': '.(error_get_last()['message'] ?? 'unknown error'));
        }
    }

    private function getQueueFile(): string
    {
        return $this->queueFile ??= $this->queuePath.'/'.self::QUEUE_FILE;
    }

    private function getProcessingFile(): string
    {
        return $this->processingFile ??= $this->getQueueFile().self::PROCESSING_SUFFIX;
    }

    private function getFailedFile(): string
    {
        return $this->failedFile ??= $this->getQueueFile().self::FAILED_SUFFIX;
    }

    private function ensureDirectory(): void
    {
        if (!is_dir($this->queuePath) && !@mkdir($this->queuePath, 0777, true) && !is_dir($this->queuePath)) {
            throw new \RuntimeException('Failed to create task queue directory '.$this->queuePath);
        }
    }
}
