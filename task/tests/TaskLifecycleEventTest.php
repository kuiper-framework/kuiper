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

use kuiper\task\event\TaskFailedEvent;
use kuiper\task\event\TaskProcessedEvent;
use kuiper\task\exception\RetryException;
use kuiper\task\fixture\FooTask;
use kuiper\task\fixture\FooTaskProcessor;
use kuiper\task\fixture\RecordingEventDispatcher;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\NullLogger;
use kuiper\task\file\FileQueue;

/**
 * 失败生命周期事件测试（文件驱动，免真实服务）：TaskProcessedEvent /
 * TaskFailedEvent 在各处置点经容器事件总线派发，处置语义与事件派发
 * 解耦（监听器异常不影响处置流程）.
 */
class TaskLifecycleEventTest extends TestCase
{
    private string $queuePath;

    private ?FileQueue $queue = null;

    protected function setUp(): void
    {
        $this->queuePath = sys_get_temp_dir().'/kuiper-task-event-test-'.getmypid().'/'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        $this->removeDir(dirname($this->queuePath));
    }

    public function testSuccessfulProcessingDispatchesTaskProcessedEvent(): void
    {
        $dispatcher = new RecordingEventDispatcher(fn (TaskEvent $event) => $this->queue->dispatch($event));
        $queue = $this->createQueue($dispatcher, new FooTaskProcessor());
        $queue->put(new FooTask('ok'));

        self::assertSame(1, $queue->consume());

        /** @var list<TaskProcessedEvent> $events */
        $events = $dispatcher->eventsOfType(TaskProcessedEvent::class);
        self::assertCount(1, $events);
        self::assertInstanceOf(FooTask::class, $events[0]->task);
        self::assertSame('file', $events[0]->driver);
        self::assertSame('ok', $events[0]->task->arg);
    }

    public function testRetryExceptionDispatchesTaskFailedEventWithRetryDisposition(): void
    {
        $dispatcher = new RecordingEventDispatcher(fn (TaskEvent $event) => $this->queue->dispatch($event));
        $queue = $this->createQueue($dispatcher, new class() implements ProcessorInterface {
            public function process(TaskInterface $task)
            {
                throw new RetryException(delay: 30, maxRetries: 5);
            }
        });
        $queue->put(new FooTask('retry-me'));

        self::assertSame(0, $queue->consume());

        /** @var list<TaskFailedEvent> $events */
        $events = $dispatcher->eventsOfType(TaskFailedEvent::class);
        self::assertCount(1, $events, 'RetryException 写回重投派发 TaskFailedEvent');
        self::assertSame(TaskFailedEvent::DISPOSITION_RETRY, $events[0]->disposition);
        self::assertInstanceOf(RetryException::class, $events[0]->throwable);
        self::assertSame('retry-me', $events[0]->task->arg);
    }

    public function testRetryExhaustionDispatchesTaskFailedEventWithFailedFileDisposition(): void
    {
        $now = 2_000_000;
        $queueRef = null;
        $dispatcher = new RecordingEventDispatcher(static function (TaskEvent $event) use (&$queueRef): void {
            $queueRef->dispatch($event);
        });
        $queue = new FileQueue($this->queuePath, static function () use (&$now): int { return $now; });
        $queue->setContainer($this->createContainer($dispatcher, null));
        $queue->setLogger(new NullLogger());
        $queueRef = $queue;
        $queue->registerProcessor(FooTask::class, new class() implements ProcessorInterface {
            public function process(TaskInterface $task)
            {
                throw new RetryException(delay: 0, maxRetries: 0);
            }
        });
        $queue->put(new FooTask('exhausted'));

        // maxRetries=0：第 1 轮 attempts=0 <= 0 → retry；第 2 轮 attempts=1 > 0 → failed-file
        $queue->consume();
        $dispatcher->events = [];
        $now += 1;
        self::assertSame(0, $queue->consume());

        /** @var list<TaskFailedEvent> $events */
        $events = $dispatcher->eventsOfType(TaskFailedEvent::class);
        self::assertCount(1, $events, '重试超限落失败文件派发 TaskFailedEvent');
        self::assertSame(TaskFailedEvent::DISPOSITION_FAILED_FILE, $events[0]->disposition);
        self::assertFileExists($this->queuePath.'/queue.txt.failed');
    }

    public function testUnhandledExceptionDispatchesTaskFailedEventWithFailedFileDisposition(): void
    {
        $dispatcher = new RecordingEventDispatcher(fn (TaskEvent $event) => $this->queue->dispatch($event));
        $queue = $this->createQueue($dispatcher, new class() implements ProcessorInterface {
            public function process(TaskInterface $task)
            {
                throw new \RuntimeException('boom');
            }
        });
        $queue->put(new FooTask('crash'));

        self::assertSame(0, $queue->consume());

        /** @var list<TaskFailedEvent> $events */
        $events = $dispatcher->eventsOfType(TaskFailedEvent::class);
        self::assertCount(1, $events, '普通异常落失败文件派发 TaskFailedEvent');
        self::assertSame(TaskFailedEvent::DISPOSITION_FAILED_FILE, $events[0]->disposition);
        self::assertSame('boom', $events[0]->throwable->getMessage());
    }

    public function testListenerFailureDoesNotBreakProcessing(): void
    {
        // 生命周期事件监听器抛异常：成功处置照常落地（通知型事件语义——
        // TaskEvent 分发链的异常属于处理失败，不在此列）
        $thrower = static function (object $event): void {
            if ($event instanceof TaskProcessedEvent || $event instanceof TaskFailedEvent) {
                throw new \RuntimeException('listener down');
            }
        };
        $dispatcher = new RecordingEventDispatcher(fn (TaskEvent $event) => $this->queue->dispatch($event), $thrower);
        $queue = $this->createQueue($dispatcher, new FooTaskProcessor());
        $queue->put(new FooTask('still-ok'));

        self::assertSame(1, $queue->consume(), '监听器异常不中断消费处置');
        self::assertCount(1, $dispatcher->events, '事件仍被派发（异常已被驱动吞掉）');
    }

    public function testNoEventBusSkipsDispatching(): void
    {
        // 容器没有事件总线：生命周期事件静默跳过，处置流程不受影响
        $queue = $this->createQueue(null, new FooTaskProcessor());
        $queue->put(new FooTask('no-bus'));

        self::assertSame(1, $queue->consume());
    }

    private function createQueue(?RecordingEventDispatcher $dispatcher, ProcessorInterface $processor): FileQueue
    {
        $queue = new FileQueue($this->queuePath);
        $queue->setContainer($this->createContainer($dispatcher, $processor));
        $queue->setLogger(new NullLogger());
        $queue->registerProcessor(FooTask::class, $processor);
        $this->queue = $queue;

        return $queue;
    }

    private function createContainer(?RecordingEventDispatcher $dispatcher, ?ProcessorInterface $processor): ContainerInterface
    {
        return new class($dispatcher, $processor) implements ContainerInterface {
            public function __construct(
                private readonly ?RecordingEventDispatcher $dispatcher,
                private readonly ?ProcessorInterface $processor,
            ) {
            }

            public function get(string $id): mixed
            {
                return match ($id) {
                    EventDispatcherInterface::class => $this->dispatcher,
                    default => $this->processor,
                };
            }

            public function has(string $id): bool
            {
                return EventDispatcherInterface::class === $id
                    ? null !== $this->dispatcher
                    : null !== $this->processor;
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
