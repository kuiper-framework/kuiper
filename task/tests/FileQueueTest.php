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
use kuiper\task\exception\TaskProcessorNotFoundException;
use kuiper\task\fixture\FooTask;
use kuiper\task\fixture\FooTaskProcessor;
use kuiper\task\fixture\MarkedTask;
use kuiper\task\fixture\OrphanTask;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\NullLogger;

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
        $taskId = $this->queue->put(new FooTask('hello'));

        self::assertSame(1, $taskId);
        $file = $this->queuePath.'/queue.txt';
        self::assertFileExists($file);
        $line = trim((string) file_get_contents($file));
        self::assertNotFalse($line);
        $task = unserialize((string) base64_decode($line, true));
        self::assertInstanceOf(FooTask::class, $task);
        self::assertSame('hello', $task->arg);
    }

    public function testPutSequenceIncrements(): void
    {
        self::assertSame(1, $this->queue->put(new FooTask('a')));
        self::assertSame(2, $this->queue->put(new FooTask('b')));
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
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('onFinish');
        $this->queue->put(new FooTask('x'), -1, static function (): void {
        });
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

    public function testConsumeSwallowsProcessorException(): void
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

        self::assertSame(2, $processed, '处理器异常被 dispatch 吞掉（对齐一期语义），批次继续');
        self::assertCount(1, $this->processor->processed, '异常任务被丢弃，后续任务正常执行');
        self::assertFileDoesNotExist($this->queuePath.'/queue.txt.processing');
    }

    public function testConsumeRecoversAbandonedProcessingFile(): void
    {
        // 模拟上一消费进程被 SIGKILL：processing 残留、队列文件不存在
        file_put_contents($this->queuePath.'/queue.txt.processing', base64_encode(serialize(new FooTask('orphan')))."\n");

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
