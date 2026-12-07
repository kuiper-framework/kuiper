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

use kuiper\task\fixture\ConventionTask;
use kuiper\task\fixture\ConventionTaskProcessor;
use kuiper\task\fixture\FooTask;
use kuiper\task\fixture\FooTaskProcessor;
use kuiper\task\fixture\MarkedTask;
use kuiper\task\fixture\OrphanTask;
use kuiper\task\fixture\StubSwooleServer;
use kuiper\task\exception\TaskProcessorNotFoundException;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use kuiper\task\swoole\Queue;

/**
 * swoole 驱动队列单元测试：所有用例经 setUp 依赖 StubSwooleServer
 * （继承 \Swoole\Server），无 ext-swoole 环境整类 skip.
 *
 * @requires extension swoole
 */
class QueueTest extends TestCase
{
    private StubSwooleServer $server;

    protected function setUp(): void
    {
        $this->server = StubSwooleServer::shared();
        $this->server->resetCalls();
    }

    public function testPutDispatchesTaskToSwooleServer(): void
    {
        $queue = $this->createQueue();
        $task = new FooTask('hello');

        $handle = $queue->put($task);

        self::assertSame('1', $handle->getId(), 'TaskHandle id 为 server 分配的 taskId');
        self::assertCount(1, $this->server->taskCalls);
        self::assertSame($task, $this->server->taskCalls[0]['data'], '任务对象原样透传给 Swoole task()');
        self::assertSame(-1, $this->server->taskCalls[0]['workerId'], 'v0.9 起投递固定由 Swoole 派发（workerId=-1）');
        self::assertSame(
            ['delay', 'priority', 'tube', 'ttr', 'stat', 'onFinish'],
            array_keys(get_object_vars($queue->capabilities())),
            '能力位集冻结：六个声明位'
        );
    }

    public function testPutThrowsWhenProcessorNotFound(): void
    {
        $queue = $this->createQueue();

        // 投递侧预检：找不到处理器立即失败，任务不进队列
        $this->expectException(TaskProcessorNotFoundException::class);
        try {
            $queue->put(new OrphanTask());
        } finally {
            self::assertSame([], $this->server->taskCalls, '预检失败时任务不投递');
        }
    }

    public function testPutThrowsWhenServerTaskReturnsFalse(): void
    {
        // server 未运行 / 无可用 task worker：Swoole 的 task() 返回 false，
        // 显式失败而不是退化成 id "0" 让任务静默丢失
        $queue = $this->createQueue();
        $this->server->taskReturnsFalse = true;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('server->task() returned false');
        try {
            $queue->put(new FooTask('lost'));
        } finally {
            self::assertCount(1, $this->server->taskCalls, '任务确实派发过（失败来自 server 返回值）');
        }
    }

    public function testResolveProcessorByAttribute(): void
    {
        $queue = $this->createQueue();
        $processor = new FooTaskProcessor();
        $queue->setContainer($this->createContainer([FooTaskProcessor::class => $processor]));

        $resolved = $queue->getProcessor(new MarkedTask(1));

        self::assertSame($processor, $resolved, '#[TaskProcessor] 标注按 name 从容器解析');
    }

    public function testResolveProcessorByConventionClassName(): void
    {
        $queue = $this->createQueue();
        $processor = new ConventionTaskProcessor();
        $queue->setContainer($this->createContainer([ConventionTaskProcessor::class => $processor]));

        $resolved = $queue->getProcessor(new ConventionTask());

        self::assertSame($processor, $resolved, '{任务类}Processor 约定名兜底');
    }

    public function testGetProcessorThrowsWithoutContainerForStringHandler(): void
    {
        // 裸 Queue（未 setContainer）：字符串处理器无法惰性解析
        $queue = new Queue($this->server);
        $queue->setLogger(new NullLogger());

        $this->expectException(\InvalidArgumentException::class);
        $queue->registerProcessor(MarkedTask::class, FooTaskProcessor::class);
    }

    public function testRegisterProcessorRejectsNonProcessorHandler(): void
    {
        $queue = $this->createQueue();
        $queue->setContainer($this->createContainer([FooTask::class => new FooTask('x')]));

        $this->expectException(\InvalidArgumentException::class);
        $queue->registerProcessor(MarkedTask::class, FooTask::class);
    }

    public function testDispatchInjectsTaskEventAndFinishesWithResult(): void
    {
        $queue = $this->createQueue();
        $processor = new FooTaskProcessor();
        $queue->setContainer($this->createContainer([FooTaskProcessor::class => $processor]));

        $task = new FooTask('hello');
        $event = new TaskEvent(42, 0, $task);
        $event->setServer($this->server);
        $queue->dispatch($event);

        self::assertCount(1, $processor->processed);
        self::assertSame(['foo:hello'], $this->server->finishCalls, 'processor 返回非 null → server->finish 回传结果');
        self::assertSame(42, $task->getTaskId(), '分发前注入 taskId');
        self::assertSame(0, $task->getFromWorkerId());
    }

    public function testDispatchPropagatesProcessorException(): void
    {
        $queue = $this->createQueue();
        $queue->registerProcessor(FooTask::class, new class() implements ProcessorInterface {
            public function process(TaskInterface $task)
            {
                throw new \RuntimeException('boom');
            }
        });

        $event = new TaskEvent(1, 0, new FooTask('x'));
        $event->setServer($this->server);

        // v0.9 P1 起 dispatch 异常向上传播：RetryException / 其他异常由
        // 消费端（驱动层）统一处置；swoole 消费端在 SwooleTaskServerExtension
        // 捕获（记录后丢弃）
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('boom');
        $queue->dispatch($event);
        self::assertSame([], $this->server->finishCalls, '异常后不回传 finish');
    }

    public function testDispatchWithoutFinishWhenProcessorReturnsNull(): void
    {
        $queue = $this->createQueue();
        $queue->registerProcessor(FooTask::class, new class() implements ProcessorInterface {
            public function process(TaskInterface $task)
            {
                return null;
            }
        });

        $event = new TaskEvent(1, 0, new FooTask('x'));
        $event->setServer($this->server);
        $queue->dispatch($event);

        self::assertSame([], $this->server->finishCalls, '返回 null 不触发 finish');
    }

    public function testOnFinishCallbackPassedThrough(): void
    {
        $queue = $this->createQueue();
        $queue->registerProcessor(FooTask::class, new CallbackProcessor(static fn (TaskInterface $task) => 'done'));

        $queue->put(new FooTask('x'), new PutOptions(onFinish: static function ($server, $id, $result): void {}));

        self::assertNotNull($this->server->taskCalls[0]['finishCallback'], 'onFinish 回调透传给 Swoole task()');
    }

    private function createQueue(): Queue
    {
        $queue = new Queue($this->server);
        $queue->setLogger(new NullLogger());
        // FooTask 走 {任务类}Processor 约定名解析，字符串处理器需要容器
        $queue->setContainer($this->createContainer([FooTaskProcessor::class => new FooTaskProcessor()]));

        return $queue;
    }

    /**
     * @param array<string, mixed> $entries
     */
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
}
