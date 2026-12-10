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

use kuiper\task\beanstalk\BeanstalkQueue;
use kuiper\task\event\TaskFailedEvent;
use kuiper\task\event\TaskProcessedEvent;
use kuiper\task\exception\RetryException;
use kuiper\task\fixture\FooTask;
use kuiper\task\fixture\FooTaskProcessor;
use kuiper\task\fixture\RecordingEventDispatcher;
use kuiper\task\support\BeanstalkConnection;
use Pheanstalk\Pheanstalk;
use Pheanstalk\Values\TubeName;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * beanstalkd 驱动生命周期事件集成测试：TaskProcessedEvent /
 * TaskFailedEvent 经容器事件总线派发（真实 beanstalkd，服务不可用
 * 整类 skip）.
 */
class BeanstalkQueueEventTest extends TestCase
{
    private const DEFAULT_ENDPOINT = '127.0.0.1:11300';

    private string $host;

    private int $port;

    private string $tube;

    private Pheanstalk $pheanstalk;

    protected function setUp(): void
    {
        [$host, $port] = explode(':', (string) (getenv('TASK_BEANSTALK_TEST_DSN') ?: self::DEFAULT_ENDPOINT));
        $this->host = $host;
        $this->port = (int) $port;
        $conn = @fsockopen($this->host, $this->port, $errno, $errstr, 1);
        if (false === $conn) {
            $this->markTestSkipped("beanstalkd 不可用（{$this->host}:{$this->port}）：$errstr");
        }
        fclose($conn);

        $this->tube = 'p0-events-'.bin2hex(random_bytes(4));
        $this->pheanstalk = BeanstalkConnection::connect($this->host, $this->port);
    }

    protected function tearDown(): void
    {
        if (!isset($this->pheanstalk)) {
            return;
        }
        try {
            $this->pheanstalk->useTube(new TubeName($this->tube));
            foreach (['peekReady', 'peekDelayed', 'peekBuried'] as $peek) {
                while (null !== ($job = $this->pheanstalk->{$peek}())) {
                    $this->pheanstalk->delete($job);
                }
            }
        } catch (\Throwable) {
            // 清理失败不影响测试结果
        }
    }

    public function testSuccessfulProcessingDispatchesTaskProcessedEvent(): void
    {
        [$queue, $dispatcher] = $this->createQueue(new FooTaskProcessor());
        $queue->put(new FooTask('ok'));

        self::assertSame(1, $queue->consume());

        /** @var list<TaskProcessedEvent> $events */
        $events = $dispatcher->eventsOfType(TaskProcessedEvent::class);
        self::assertCount(1, $events);
        self::assertSame('beanstalkd', $events[0]->driver);
        self::assertSame('ok', $events[0]->task->arg);
        self::assertNotSame('', $events[0]->taskId, 'taskId 携带 beanstalkd jobId');
    }

    public function testRetryExceptionDispatchesTaskFailedEventWithRetryDisposition(): void
    {
        [$queue, $dispatcher] = $this->createQueue(new class implements ProcessorInterface {
            public function process(TaskInterface $task)
            {
                throw new RetryException(delay: 30, maxRetries: 5);
            }
        });
        $queue->put(new FooTask('retry-me'));

        self::assertSame(0, $queue->consume());

        /** @var list<TaskFailedEvent> $events */
        $events = $dispatcher->eventsOfType(TaskFailedEvent::class);
        self::assertCount(1, $events);
        self::assertSame(TaskFailedEvent::DISPOSITION_RETRY, $events[0]->disposition);
        self::assertSame('beanstalkd', $events[0]->driver);
    }

    public function testUnhandledExceptionDispatchesTaskFailedEventWithBuriedDisposition(): void
    {
        [$queue, $dispatcher] = $this->createQueue(new class implements ProcessorInterface {
            public function process(TaskInterface $task)
            {
                throw new \RuntimeException('boom');
            }
        });
        $queue->put(new FooTask('crash'));

        self::assertSame(0, $queue->consume());

        /** @var list<TaskFailedEvent> $events */
        $events = $dispatcher->eventsOfType(TaskFailedEvent::class);
        self::assertCount(1, $events);
        self::assertSame(TaskFailedEvent::DISPOSITION_BURIED, $events[0]->disposition);
    }

    /**
     * @return array{0: BeanstalkQueue, 1: RecordingEventDispatcher}
     */
    private function createQueue(ProcessorInterface $processor): array
    {
        $queue = BeanstalkQueue::create([['host' => $this->host, 'port' => $this->port]], $this->tube);
        $dispatcher = new RecordingEventDispatcher(static function (TaskEvent $event) use ($queue): void {
            $queue->dispatch($event);
        });
        $queue->setContainer(new class($dispatcher, $processor) implements \Psr\Container\ContainerInterface {
            public function __construct(
                private readonly RecordingEventDispatcher $dispatcher,
                private readonly ProcessorInterface $processor,
            ) {
            }

            public function get(string $id): mixed
            {
                return \Psr\EventDispatcher\EventDispatcherInterface::class === $id ? $this->dispatcher : $this->processor;
            }

            public function has(string $id): bool
            {
                return true;
            }
        });
        $queue->setLogger(new NullLogger());
        $queue->registerProcessor(FooTask::class, $processor);

        return [$queue, $dispatcher];
    }
}
