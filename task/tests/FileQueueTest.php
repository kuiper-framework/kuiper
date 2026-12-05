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

use kuiper\event\EventDispatcher;
use kuiper\task\exception\RetryException;
use kuiper\task\exception\TaskProcessorNotFoundException;
use kuiper\task\exception\UnsupportedCapabilityException;
use kuiper\task\fixture\FooTask;
use kuiper\task\fixture\FooTaskProcessor;
use kuiper\task\fixture\MarkedTask;
use kuiper\task\fixture\OrphanTask;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\NullLogger;
use kuiper\task\file\FileQueue;

class FileQueueTest extends TestCase
{
    private string $queuePath;

    private FileQueue $queue;

    private FooTaskProcessor $processor;

    protected function setUp(): void
    {
        $this->queuePath = sys_get_temp_dir().'/kuiper-file-queue-test-'.getmypid().'-'.mt_rand();
        mkdir($this->queuePath, 0777, true);
        $this->processor = new FooTaskProcessor();
        $this->queue = new FileQueue($this->queuePath);
        $this->queue->setContainer($this->createContainer([FooTaskProcessor::class => $this->processor]));
        $this->queue->setLogger(new NullLogger());
        $this->queue->registerProcessor(FooTask::class, $this->processor);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->queuePath);
    }

    public function testPutAppendsSerializedTaskLine(): void
    {
        $handle = $this->queue->put(new FooTask('hello'));

        self::assertSame('1', $handle->getId());
        $file = $this->queuePath.'/queue.txt';
        self::assertFileExists($file);
        $line = trim((string) file_get_contents($file));
        self::assertNotFalse($line);
        $stored = unserialize((string) base64_decode($line, true));
        self::assertInstanceOf(StoredTask::class, $stored, '行格式为 StoredTask 信封（任务本体 + 元数据）');
        self::assertSame('hello', $stored->task->arg);
        self::assertSame(0, $stored->availableAt, '无延迟投递 availableAt=0');
        self::assertSame(0, $stored->attempts);
    }

    public function testPutSequenceIncrements(): void
    {
        self::assertSame('1', $this->queue->put(new FooTask('a'))->getId());
        self::assertSame('2', $this->queue->put(new FooTask('b'))->getId());
        self::assertCount(2, (array) file($this->queuePath.'/queue.txt'));
    }

    public function testPutFailsWhenProcessorNotFound(): void
    {
        $this->expectException(TaskProcessorNotFoundException::class);
        try {
            $this->queue->put(new OrphanTask());
        } finally {
            self::assertFileDoesNotExist($this->queuePath.'/queue.txt', '预检失败不写文件');
        }
    }

    public function testPutRejectsOnFinishCallback(): void
    {
        // 能力错配 fail-fast：文件驱动 onFinish 能力位为 false，非默认值即抛
        $this->expectException(UnsupportedCapabilityException::class);
        $this->expectExceptionMessage('onFinish');
        $this->queue->put(new FooTask('x'), new PutOptions(onFinish: static function (): void {
        }));
    }

    public function testPutRejectsUnsupportedOptions(): void
    {
        foreach ([
            'priority' => new PutOptions(priority: 10),
            'tube' => new PutOptions(tube: 'important'),
            'ttr' => new PutOptions(ttr: 600),
        ] as $capability => $options) {
            try {
                $this->queue->put(new FooTask('x'), $options);
                self::fail("文件驱动不支持 $capability，应抛能力错配异常");
            } catch (UnsupportedCapabilityException $e) {
                self::assertStringContainsString($capability, $e->getMessage());
            }
        }
        self::assertFileDoesNotExist($this->queuePath.'/queue.txt', '能力错配失败不写文件');
    }

    public function testConsumeDispatchesTaskAndCleansUpFiles(): void
    {
        $this->queue->put(new FooTask('hello'));

        $processed = $this->queue->consume();

        self::assertSame(1, $processed);
        self::assertCount(1, $this->processor->processed);
        self::assertInstanceOf(FooTask::class, $this->processor->processed[0]);
        self::assertSame('hello', $this->processor->processed[0]->arg);
        self::assertFileDoesNotExist($this->queuePath.'/queue.txt');
        self::assertFileDoesNotExist($this->queuePath.'/queue.txt.processing');
    }

    public function testConsumeReturnsZeroWhenQueueEmpty(): void
    {
        self::assertSame(0, $this->queue->consume());
    }

    public function testConsumeProcessesTasksInOrder(): void
    {
        $this->queue->put(new FooTask('a'));
        $this->queue->put(new FooTask('b'));
        $this->queue->put(new FooTask('c'));

        $processed = $this->queue->consume();

        self::assertSame(3, $processed);
        self::assertSame(
            ['a', 'b', 'c'],
            array_map(static fn (FooTask $t) => $t->arg, $this->processor->processed)
        );
    }

    public function testConsumeDeduplicatesIdenticalSerializedTasks(): void
    {
        // 两个内容完全相同的任务串只处理一次；不同任务正常处理
        $this->queue->put(new FooTask('same'));
        $this->queue->put(new FooTask('same'));
        $this->queue->put(new FooTask('other'));

        $processed = $this->queue->consume();

        self::assertSame(2, $processed, '重复任务串去重后只处理一次');
        self::assertSame(['same', 'other'], array_map(static fn (FooTask $t) => $t->arg, $this->processor->processed));
    }

    public function testGracefulStopWritesBackRemainingTasks(): void
    {
        $this->queue->put(new FooTask('a'));
        $this->queue->put(new FooTask('b'));
        $this->queue->put(new FooTask('c'));

        // 第一个任务处理完后 shouldStop 返回 true：剩余 b、c 写回队列
        $calls = 0;
        $processed = $this->queue->consume(static function () use (&$calls): bool {
            ++$calls;

            return $calls > 1;
        });

        self::assertSame(1, $processed);
        self::assertSame(['a'], array_map(static fn (FooTask $t) => $t->arg, $this->processor->processed));
        self::assertFileDoesNotExist($this->queuePath.'/queue.txt.processing', '写回后 processing 清理');
        $file = $this->queuePath.'/queue.txt';
        self::assertFileExists($file, '剩余任务写回队列文件');
        $lines = array_values(array_filter(array_map('trim', (array) file($file))));
        self::assertCount(2, $lines);

        // 写回的任务可被下一轮继续消费
        $this->processor->processed = [];
        $processed = $this->queue->consume();
        self::assertSame(2, $processed);
        self::assertSame(['b', 'c'], array_map(static fn (FooTask $t) => $t->arg, $this->processor->processed));
    }

    public function testGracefulStopBeforeFirstTaskKeepsWholeBatch(): void
    {
        $this->queue->put(new FooTask('a'));

        $processed = $this->queue->consume(static fn (): bool => true);

        self::assertSame(0, $processed);
        self::assertCount(0, $this->processor->processed);
        self::assertFileExists($this->queuePath.'/queue.txt');
    }

    public function testConsumeMovesFailedTaskToFailedQueue(): void
    {
        $this->queue->registerProcessor(MarkedTask::class, new class() implements ProcessorInterface {
            public function process(TaskInterface $task)
            {
                throw new \RuntimeException('boom');
            }
        });
        $this->queue->put(new MarkedTask(1));
        $this->queue->put(new FooTask('after'));

        $processed = $this->queue->consume();

        self::assertSame(1, $processed, '毒任务不计入处理数，批次继续');
        self::assertCount(1, $this->processor->processed, '失败任务落失败队列文件，后续任务正常执行');
        $failedFile = $this->queuePath.'/queue.txt.failed';
        self::assertFileExists($failedFile, '毒任务兜底：失败队列文件');
        $failedLines = array_values(array_filter(array_map('trim', (array) file($failedFile))));
        self::assertCount(1, $failedLines);
        $failed = unserialize((string) base64_decode($failedLines[0], true));
        self::assertInstanceOf(StoredTask::class, $failed);
        self::assertInstanceOf(MarkedTask::class, $failed->task, '失败行保留任务本体可重放');
        self::assertFileDoesNotExist($this->queuePath.'/queue.txt.processing');
    }

    public function testConsumeRecoversAbandonedProcessingFile(): void
    {
        // 模拟上一消费进程被 SIGKILL：processing 残留、队列文件不存在
        file_put_contents($this->queuePath.'/queue.txt.processing', base64_encode(serialize(new StoredTask(new FooTask('orphan'))))."\n");

        $processed = $this->queue->consume();

        self::assertSame(1, $processed, '崩溃残留批次被回收并消费');
        self::assertSame(['orphan'], array_map(static fn (FooTask $t) => $t->arg, $this->processor->processed));
        self::assertFileDoesNotExist($this->queuePath.'/queue.txt.processing');
    }

    public function testConsumeRoutesThroughEventDispatcher(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(TaskEvent::class, new TaskEventListener($this->queue));
        $queue = new FileQueue($this->queuePath);
        $queue->setContainer($this->createContainer([
            FooTaskProcessor::class => $this->processor,
            EventDispatcherInterface::class => $dispatcher,
        ]));
        $queue->setLogger(new NullLogger());
        $queue->registerProcessor(FooTask::class, $this->processor);
        $queue->put(new FooTask('via-bus'));

        $processed = $queue->consume();

        self::assertSame(1, $processed, '事件总线经 TaskEventListener 转发回队列分发');
        self::assertCount(1, $this->processor->processed);
    }

    public function testConsumeTaskEventContext(): void
    {
        $this->queue->put(new FooTask('ctx'));
        $this->queue->consume();

        self::assertCount(1, $this->processor->processed);
        $task = $this->processor->processed[0];
        self::assertSame(0, $task->getFromWorkerId(), '文件驱动无来源 worker，fromWorkerId 固定 0');
        self::assertGreaterThan(0, $task->getTaskId(), '消费序号分配 taskId');
    }

    public function testCapabilitiesDeclareDelayOnly(): void
    {
        $caps = $this->queue->capabilities();

        self::assertTrue($caps->delay, '文件驱动支持延迟任务（availableAt 行内标记）');
        self::assertFalse($caps->priority);
        self::assertFalse($caps->tube, 'P1 文件驱动单文件队列，tube 不支持');
        self::assertFalse($caps->ttr);
        self::assertFalse($caps->stat);
        self::assertFalse($caps->onFinish);
        self::assertSame('delay', $caps->describe());
    }

    public function testDelayedTaskIsSkippedUntilAvailable(): void
    {
        $now = 1_000_000;
        $queue = new FileQueue($this->queuePath, static function () use (&$now): int { return $now; });
        $queue->setContainer($this->createContainer([FooTaskProcessor::class => $this->processor]));
        $queue->setLogger(new NullLogger());
        $queue->registerProcessor(FooTask::class, $this->processor);

        $queue->put(new FooTask('later'), new PutOptions(delay: 60));
        $queue->put(new FooTask('now'));

        // 未到期任务跳过写回，到期任务正常处理
        $processed = $queue->consume();
        self::assertSame(1, $processed);
        self::assertSame(['now'], array_map(static fn (FooTask $t) => $t->arg, $this->processor->processed));
        self::assertFileExists($this->queuePath.'/queue.txt', '未到期任务写回队列');

        // 时钟推进到期后，延迟任务可消费
        $now += 61;
        $processed = $queue->consume();
        self::assertSame(1, $processed);
        self::assertSame(['now', 'later'], array_map(static fn (FooTask $t) => $t->arg, $this->processor->processed));
        self::assertFileDoesNotExist($this->queuePath.'/queue.txt');
    }

    public function testRetryExceptionRequeuesWithAttemptsUntilExhausted(): void
    {
        $now = 2_000_000;
        $queue = new FileQueue($this->queuePath, static function () use (&$now): int { return $now; });
        $queue->setContainer($this->createContainer([FooTaskProcessor::class => $this->processor]));
        $queue->setLogger(new NullLogger());
        $queue->registerProcessor(FooTask::class, new class() implements ProcessorInterface {
            public function process(TaskInterface $task)
            {
                throw new RetryException(delay: 30, maxRetries: 2);
            }
        });

        $queue->put(new FooTask('flaky'));

        // 第 1 次消费：attempt 0 <= maxRetries 2 → 写回（attempts=1，30s 后到期）
        self::assertSame(0, $queue->consume(), '重试不计入处理数');
        $line = trim((string) file_get_contents($this->queuePath.'/queue.txt'));
        $stored = unserialize((string) base64_decode($line, true));
        self::assertInstanceOf(StoredTask::class, $stored);
        self::assertSame(1, $stored->attempts);
        self::assertSame($now + 30, $stored->availableAt, 'RetryException delay 映射 availableAt');

        // 第 2 次消费（退避期内）：跳过写回，不消耗重试计数
        $queue->consume();
        $stored = unserialize((string) base64_decode(trim((string) file_get_contents($this->queuePath.'/queue.txt')), true));
        self::assertInstanceOf(StoredTask::class, $stored);
        self::assertSame(1, $stored->attempts, '退避期内不重复计数');

        // 时钟推进到退避后：第 2 次尝试 → attempts=1 → 写回 attempts=2
        $now += 31;
        self::assertSame(0, $queue->consume());
        $stored = unserialize((string) base64_decode(trim((string) file_get_contents($this->queuePath.'/queue.txt')), true));
        self::assertInstanceOf(StoredTask::class, $stored);
        self::assertSame(2, $stored->attempts, 'attempts 逐次累加');

        // 第 3 次尝试：attempts=2 未超过阈值（attempts > maxRetries 才落失败文件，
        // 与 beanstalkd 驱动 releases > maxRetries 对称）→ 写回 attempts=3
        $now += 31;
        self::assertSame(0, $queue->consume());
        $stored = unserialize((string) base64_decode(trim((string) file_get_contents($this->queuePath.'/queue.txt')), true));
        self::assertInstanceOf(StoredTask::class, $stored);
        self::assertSame(3, $stored->attempts);

        // 第 4 次尝试：attempts=3 > maxRetries=2 → 落失败文件（maxRetries=N 总运行 N+2 次）
        $now += 31;
        self::assertSame(0, $queue->consume(), '重试超限不再写回');
        $failedFile = $this->queuePath.'/queue.txt.failed';
        self::assertFileExists($failedFile, '重试超限落失败队列文件（对照 beanstalkd bury）');
        $failed = unserialize((string) base64_decode(trim((string) file_get_contents($failedFile)), true));
        self::assertInstanceOf(StoredTask::class, $failed);
        self::assertSame(3, $failed->attempts);
    }

    public function testCorruptedLineMovesToFailedQueue(): void
    {
        file_put_contents($this->queuePath.'/queue.txt', "not-a-task-line\n".base64_encode(serialize(new StoredTask(new FooTask('good'))))."\n");

        $processed = $this->queue->consume();

        self::assertSame(1, $processed, '毒行不中断批次');
        $failedFile = $this->queuePath.'/queue.txt.failed';
        self::assertFileExists($failedFile, '毒行保留现场到失败队列文件');
        self::assertSame(['good'], array_map(static fn (FooTask $t) => $t->arg, $this->processor->processed));
    }

    private function createContainer(array $entries): ContainerInterface
    {
        return new class($entries) implements ContainerInterface {
            /**
             * @param array<string, mixed> $entries
             */
            public function __construct(private readonly array $entries)
            {
            }

            public function get(string $id): mixed
            {
                return $this->entries[$id];
            }

            public function has(string $id): bool
            {
                return \array_key_exists($id, $this->entries);
            }
        };
    }

    private function removeDir(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
