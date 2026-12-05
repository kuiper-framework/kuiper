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

use kuiper\runtime\event\WorkerStartEvent;
use kuiper\runtime\event\WorkerStopEvent;
use kuiper\task\command\TaskWorkerCommand;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LoggerTrait;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;

class TaskWorkerCommandTest extends TestCase
{
    public function testOnceConsumesOneBatchAndExits(): void
    {
        $consumed = 0;
        $consumer = $this->createConsumer(static function () use (&$consumed): int {
            ++$consumed;

            return 3;
        });
        $events = [];
        $dispatcher = $this->createDispatcher(static function (object $event) use (&$events): void {
            $events[] = $event;
        });
        $logger = new RecordingLogger();
        $command = new TaskWorkerCommand($consumer, $logger, $dispatcher);
        $tester = new CommandTester($command);

        $statusCode = $tester->execute(['--once' => true]);

        self::assertSame(0, $statusCode);
        self::assertSame(1, $consumed, '--once 只消费一批');
        self::assertSame(2, \count($events), '启动与退出各发一个生命周期事件');
        self::assertInstanceOf(WorkerStartEvent::class, $events[0]);
        self::assertSame(0, $events[0]->getWorkerId(), '命令进程 workerId=0');
        self::assertTrue($events[0]->isTaskWorker());
        self::assertInstanceOf(WorkerStopEvent::class, $events[1]);
        self::assertTrue($events[1]->isTaskWorker());
        self::assertTrue($logger->hasNoticeThatContains('consumed 3 task(s)'));
    }

    public function testOnceWithoutEventDispatcher(): void
    {
        $consumer = $this->createConsumer(static fn (): int => 0);
        $command = new TaskWorkerCommand($consumer, new NullLogger());
        $tester = new CommandTester($command);

        $statusCode = $tester->execute(['--once' => true]);

        self::assertSame(0, $statusCode, '容器没有事件组件时命令正常工作');
    }

    public function testLifecycleEventFailureDoesNotBreakCommand(): void
    {
        $consumer = $this->createConsumer(static fn (): int => 1);
        $dispatcher = $this->createDispatcher(static function (): void {
            throw new \RuntimeException('listener boom');
        });
        $command = new TaskWorkerCommand($consumer, new NullLogger(), $dispatcher);
        $tester = new CommandTester($command);

        $statusCode = $tester->execute(['--once' => true]);

        self::assertSame(0, $statusCode, '监听器异常不中断命令');
        self::assertStringContainsString('listener boom', $tester->getDisplay());
    }

    private function createConsumer(\Closure $behavior): ConsumerInterface
    {
        return new class($behavior) implements ConsumerInterface {
            /**
             * @var list<callable|null>
             */
            public array $calls = [];

            public function __construct(private readonly \Closure $behavior)
            {
            }

            public function consume(?callable $shouldStop = null): int
            {
                $this->calls[] = $shouldStop;

                return ($this->behavior)($shouldStop);
            }
        };
    }

    private function createDispatcher(\Closure $behavior): EventDispatcherInterface
    {
        return new class($behavior) implements EventDispatcherInterface {
            public function __construct(private readonly \Closure $behavior)
            {
            }

            public function dispatch(object $event): object
            {
                ($this->behavior)($event);

                return $event;
            }
        };
    }
}

/**
 * 记录型 logger：测试断言 notice 日志内容.
 */
class RecordingLogger implements LoggerInterface
{
    use LoggerTrait;

    /**
     * @var list<string>
     */
    public array $notices = [];

    /**
     * @param string|\Stringable $message
     */
    public function log(mixed $level, $message, array $context = []): void
    {
        if ('notice' === $level) {
            $this->notices[] = (string) $message;
        }
    }

    public function hasNoticeThatContains(string $needle): bool
    {
        foreach ($this->notices as $notice) {
            if (str_contains($notice, $needle)) {
                return true;
            }
        }

        return false;
    }
}
