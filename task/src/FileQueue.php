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

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\NullLogger;

/**
 * 任务队列（进程文件驱动）：语义对照 packagist-proxy 的 sync-daemon.
 *
 * HTTP worker 侧 {@see QueueInterface::put()} 把任务追加写入队列文件
 * （每行一个 base64(serialize(task))，FILE_APPEND + LOCK_EX 行级串行），
 * 立即返回；常驻消费进程（task-worker 命令）经 {@see ConsumerInterface::consume()}
 * 以 rename 原子抢占整批任务后逐个分发.
 *
 * 队列协议（目录下两个文件）：
 *  - `queue.txt`：待处理任务，投递侧追加、消费侧整体抢占；
 *  - `queue.txt.processing`：已被某消费进程抢占、正在处理的批次.
 *
 * 语义要点：
 *  - 抢占：rename 是原子的，多消费进程并发时同一批文件只被一个进程抢到；
 *  - 去重：同批读取的任务串完全相同（serialize 后一致）时只处理一次
 *    （对齐 sync-daemon 对重复登记请求的去重）；
 *  - 优雅退出：$shouldStop 返回 true 时当前任务处理完后停止，
 *    批内剩余任务写回队列文件，不丢任务；
 *  - 崩溃恢复：批次处理完才删除 processing 文件，进程被 SIGKILL 留下的
 *    processing 残留会在下一轮消费开头回收（读回追加进队列重新投递）；
 *    单实例消费下回收语义精确，多实例并发回收可能重复投递——
 *    文件驱动建议单 task-worker 实例部署；
 *  - 处理异常不重试：与 swoole 驱动的 dispatch 异常吞噬语义一致，
 *    失败任务记录日志后丢弃，批次继续.
 *
 * 与 swoole 驱动的语义差异（均为跨进程通道能力差异，接口不变）：
 *  - put() 的 $onFinish 不支持（无结果回传通道），传入即抛
 *    InvalidArgumentException，避免应用隐式依赖 swoole 能力；
 *  - put() 的 $workerId 仅 swoole 有意义，非默认值记录 debug 日志后忽略；
 *  - put() 返回本进程内的投递序号（swoole 的 taskId 由 server 分配）；
 *    消费侧 TaskEvent 的 taskId 为消费序号、fromWorkerId 固定 0.
 */
class FileQueue extends AbstractQueue implements ConsumerInterface
{
    protected const TAG = '['.__CLASS__.'] ';

    private const QUEUE_FILE = 'queue.txt';

    private const PROCESSING_SUFFIX = '.processing';

    private ?string $queueFile = null;

    private ?string $processingFile = null;

    private int $putSequence = 0;

    private int $consumeSequence = 0;

    public function __construct(private readonly string $queuePath)
    {
        $this->setLogger(new NullLogger());
    }

    public function put(TaskInterface $task, int $workerId = -1, ?callable $onFinish = null): int
    {
        // 与 swoole 驱动一致：投递前先解析处理器，找不到立即失败而不是进队列后静默丢弃
        $this->getProcessor($task);

        if (null !== $onFinish) {
            // 无结果回传通道：静默忽略会让应用隐式依赖 swoole 能力，显式失败
            throw new \InvalidArgumentException('File task queue does not support onFinish callback');
        }
        if (-1 !== $workerId) {
            // 指定 task worker 进程是 swoole 概念，文件驱动由消费进程统一消费
            $this->logger?->debug(static::TAG.'workerId {workerId} is ignored by file task queue', ['workerId' => $workerId]);
        }

        $this->ensureDirectory();
        $line = base64_encode(serialize($task))."\n";
        if (false === @file_put_contents($this->getQueueFile(), $line, FILE_APPEND | LOCK_EX)) {
            throw new \RuntimeException('Failed to append task to '.$this->getQueueFile().': '.(error_get_last()['message'] ?? 'unknown error'));
        }

        return ++$this->putSequence;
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

        $lines = array_values(array_unique(array_filter(array_map('trim', explode("\n", $content)))));
        $processed = 0;
        $remaining = [];
        foreach ($lines as $index => $line) {
            if (null !== $shouldStop && $shouldStop()) {
                // 优雅退出：当前任务已处理完，剩余任务写回队列（保留原始行）
                $remaining = \array_slice($lines, $index);
                break;
            }
            if ($this->consumeLine($line)) {
                ++$processed;
            }
        }

        $batchCompleted = [] === $remaining;
        if ([] !== $remaining) {
            $this->ensureDirectory();
            $batchCompleted = false !== @file_put_contents($this->getQueueFile(), implode("\n", $remaining)."\n", FILE_APPEND | LOCK_EX);
            if (!$batchCompleted) {
                $this->logger?->error(static::TAG.'failed to write back remaining tasks to '.$this->getQueueFile().': pending tasks may be lost');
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

    /**
     * 消费一行任务：反序列化 → 包装 TaskEvent 走事件总线（应用可挂
     * TaskEvent 监听器前置拦截，与 swoole 驱动语义一致）→ 分发.
     *
     * @return bool 任务是否被分发（毒行/分发异常记录日志后丢弃，返回 false）
     */
    private function consumeLine(string $line): bool
    {
        $task = @unserialize((string) base64_decode($line, true), ['allowed_classes' => true]);
        if (false === $task) {
            $this->logger?->error(static::TAG.'failed to unserialize task line, dropped');

            return false;
        }
        $event = new TaskEvent(++$this->consumeSequence, 0, $task);
        try {
            $container = $this->container;
            if (null !== $container && $container->has(EventDispatcherInterface::class)) {
                $dispatcher = $container->get(EventDispatcherInterface::class);
                if ($dispatcher instanceof EventDispatcherInterface) {
                    // 框架的 TaskEventListener 把事件转发回本队列分发；
                    // 容器没有事件组件时直调分发兜底（对照 SwooleTaskServerExtension）
                    $dispatcher->dispatch($event);
                } else {
                    $this->dispatch($event);
                }
            } else {
                $this->dispatch($event);
            }
        } catch (\Throwable $e) {
            // 事件总线异常（如应用监听器抛错）不能弄死消费进程
            $this->logger?->error(static::TAG.'task event dispatch error', [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
            ]);

            return false;
        }

        return true;
    }

    private function getQueueFile(): string
    {
        return $this->queueFile ??= $this->queuePath.'/'.self::QUEUE_FILE;
    }

    private function getProcessingFile(): string
    {
        return $this->processingFile ??= $this->getQueueFile().self::PROCESSING_SUFFIX;
    }

    private function ensureDirectory(): void
    {
        if (!is_dir($this->queuePath) && !@mkdir($this->queuePath, 0777, true) && !is_dir($this->queuePath)) {
            throw new \RuntimeException('Failed to create task queue directory '.$this->queuePath);
        }
    }
}
