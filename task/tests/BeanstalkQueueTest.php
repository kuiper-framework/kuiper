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
use kuiper\task\exception\RetryException;
use kuiper\task\exception\TaskProcessorNotFoundException;
use kuiper\task\exception\UnsupportedCapabilityException;
use kuiper\task\fixture\FooTask;
use kuiper\task\fixture\FooTaskProcessor;
use kuiper\task\fixture\MarkedTask;
use kuiper\task\fixture\OrphanTask;
use kuiper\task\support\BeanstalkConnection;
use kuiper\task\support\Wait;
use Pheanstalk\Pheanstalk;
use Pheanstalk\Values\TubeName;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * beanstalkd 驱动集成测试：跑真实 beanstalkd 服务（127.0.0.1:11300，
 * 可用 env TASK_BEANSTALK_TEST_DSN 覆盖 host:port）；服务不可用整类
 * skip（CI 无 beanstalkd 时不阻塞单测）.
 *
 * 每个用例使用独立随机 tube，互不污染.
 */
class BeanstalkQueueTest extends TestCase
{
    private const DEFAULT_ENDPOINT = '127.0.0.1:11300';

    private string $host;

    private int $port;

    private string $tube;

    private BeanstalkQueue $queue;

    private Pheanstalk $pheanstalk;

    private FooTaskProcessor $processor;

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

        $this->tube = 'p1-test-'.bin2hex(random_bytes(4));
        $this->pheanstalk = BeanstalkConnection::connect($this->host, $this->port);
        $this->processor = new FooTaskProcessor();
        $this->queue = $this->createQueue($this->processor);
    }

    protected function tearDown(): void
    {
        // 清空并删除测试 tube 的任务残留（防止拖慢其他用例的 reserve）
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
            // tube 不存在等清理失败不影响测试结果
        }
    }

    public function testPutAndConsumeRoundTrip(): void
    {
        $handle = $this->queue->put(new FooTask('hello'));

        self::assertNotSame('', $handle->getId(), 'TaskHandle 持有 beanstalkd jobId');
        $processed = $this->queue->consume();
        self::assertSame(1, $processed);
        self::assertCount(1, $this->processor->processed);
        self::assertSame('hello', $this->processor->processed[0]->arg);
        // 任务已被 delete：再次 consume 空转超时返回 0
        self::assertSame(0, $this->queue->consume());
    }

    public function testPutPayloadIsSerializedTaskDto(): void
    {
        $this->queue->put(new FooTask('dto'));

        $this->pheanstalk->useTube(new TubeName($this->tube));
        $job = $this->pheanstalk->peekReady();
        self::assertNotNull($job);
        $task = unserialize($job->getData(), ['allowed_classes' => true]);
        self::assertInstanceOf(FooTask::class, $task, '队列数据是 serialize 强类型任务 DTO（非 job-queue json 格式）');
        self::assertSame('dto', $task->arg);
    }

    public function testDelayedTaskStaysInDelayedState(): void
    {
        // delay 取 30s：断言的是「到期前不可消费」，而不是「到期前恰好
        // 不可消费」——旧值 2s 在 CI 慢机上 put→consume 之间就可能跨过
        // 2s 边界（任务已到期被消费），断言随机器负载漂移。30s 远大于
        // 单次 reserve 超时（1s）与慢机调度抖动，断言稳定。
        $handle = $this->queue->put(new FooTask('later'), new PutOptions(delay: 30));

        $stat = $this->queue->stat($handle);
        self::assertNotNull($stat);
        self::assertSame('delayed', $stat->getState(), 'delay 投递进 delayed 状态');
        // reserve 在到期前取不到（1s 超时空转返回 0）
        self::assertSame(0, $this->queue->consume());
        self::assertCount(0, $this->processor->processed);
    }

    public function testPriorityOrdering(): void
    {
        // 数值越小越优先：后投的高优先级任务先被消费
        $this->queue->put(new FooTask('normal'));
        $this->queue->put(new FooTask('urgent'), new PutOptions(priority: 1));

        $this->queue->consume();
        self::assertSame(
            ['urgent', 'normal'],
            array_map(static fn (FooTask $t) => $t->arg, $this->processor->processed),
            'priority 能力：同 tube 内低数值优先'
        );
    }

    public function testRetryExceptionReleasesThenBuriesWhenExhausted(): void
    {
        $this->queue->registerProcessor(FooTask::class, new class implements ProcessorInterface {
            public function process(TaskInterface $task)
            {
                // delay 3s > reserve 超时 1s：release 进 delayed 不会被同一
                // consume 循环的 reserve 窗口唤醒，每轮消费恰好处理一次
                throw new RetryException(delay: 3, maxRetries: 1);
            }
        });
        $handle = $this->queue->put(new FooTask('flaky'));

        // 第 1 轮消费：releases=0 <= maxRetries → release 退避重投（3s 后到期）
        self::assertSame(0, $this->queue->consume(), '重试不计入处理数');
        $stat = $this->queue->stat($handle);
        self::assertNotNull($stat);
        self::assertSame(1, $stat->getReleases(), 'RetryException 映射 release，releases 原生计数');

        // 退避到期：第 2 次运行 releases=1 > maxRetries? 否 → 继续 release
        // （releases > maxRetries 才 bury：maxRetries=N 总运行 N+2 次，对齐 job-queue 现网语义）
        // 条件轮询等退避到期（delayed → ready），不赌固定 sleep 的时序——
        // CI 慢机上 sleep(2) 期间任务可能已到期（3s 边界被跨过），固定
        // sleep 断言会随负载漂移
        self::assertTrue(
            Wait::until(fn (): bool => 'ready' === $this->queue->stat($handle)?->getState(), 15.0),
            'release 退避 3s 后任务应回到 ready',
        );
        self::assertSame(0, $this->queue->consume());
        $stat = $this->queue->stat($handle);
        self::assertNotNull($stat);
        self::assertSame(2, $stat->getReleases(), '未超限继续 release');

        // 第 3 次运行：releases=2 > maxRetries=1 → bury（毒任务兜底）
        self::assertTrue(
            Wait::until(fn (): bool => 'ready' === $this->queue->stat($handle)?->getState(), 15.0),
            '第二次 release 退避后任务回到 ready',
        );
        self::assertSame(0, $this->queue->consume());
        $stat = $this->queue->stat($handle);
        self::assertNotNull($stat);
        self::assertSame('buried', $stat->getState(), '重试超限 bury');
        self::assertSame(1, $stat->getBuries());
    }

    public function testUnhandledExceptionBuriesJob(): void
    {
        $this->queue->registerProcessor(MarkedTask::class, new class implements ProcessorInterface {
            public function process(TaskInterface $task)
            {
                throw new \RuntimeException('boom');
            }
        });
        $handle = $this->queue->put(new MarkedTask(1));

        self::assertSame(0, $this->queue->consume(), '未声明重试的失败不计处理数');
        $stat = $this->queue->stat($handle);
        self::assertNotNull($stat);
        self::assertSame('buried', $stat->getState(), '毒任务兜底：普通异常 bury');
    }

    public function testCorruptedPayloadBuriesJob(): void
    {
        // 直接往 tube 投非 serialize 数据（毒 payload）
        $this->pheanstalk->useTube(new TubeName($this->tube));
        $this->pheanstalk->put('not-a-serialized-task');

        self::assertSame(0, $this->queue->consume());
        $job = $this->pheanstalk->peekBuried();
        self::assertNotNull($job, '毒 payload bury 保留现场');
    }

    public function testStatMapsBeanstalkJobStats(): void
    {
        $handle = $this->queue->put(new FooTask('tracked'), new PutOptions(priority: 512, ttr: 120));

        $stat = $this->queue->stat($handle);
        self::assertNotNull($stat);
        self::assertSame($handle->getId(), $stat->getId());
        self::assertSame($this->tube, $stat->getTube());
        self::assertSame('ready', $stat->getState());
        self::assertSame(512, $stat->getPriority(), 'PutOptions.priority 透传');
        self::assertSame(120, $stat->getTtr(), 'PutOptions.ttr 透传');

        // 消费完成后任务被删除：stat 返回 null
        $this->queue->consume();
        self::assertNull($this->queue->stat($handle), '已删除任务 stat 为 null');
    }

    public function testTubeIsolation(): void
    {
        // 往其他 tube 投递：本驱动只 watch 自己的 tube，不消费
        $this->pheanstalk->useTube(new TubeName('p1-test-other-'.bin2hex(random_bytes(4))));
        $this->pheanstalk->put(serialize(new FooTask('other-tube')));

        self::assertSame(0, $this->queue->consume(), 'tube 隔离：不消费其他 tube 的任务');
        self::assertCount(0, $this->processor->processed);

        // 自己 tube 的任务正常消费
        $this->queue->put(new FooTask('my-tube'));
        self::assertSame(1, $this->queue->consume());
        self::assertSame(['my-tube'], array_map(static fn (FooTask $t) => $t->arg, $this->processor->processed));
    }

    public function testCapabilitiesDeclareFullSemanticsWithoutOnFinish(): void
    {
        $caps = $this->queue->capabilities();

        self::assertTrue($caps->delay);
        self::assertTrue($caps->priority);
        self::assertTrue($caps->tube);
        self::assertTrue($caps->ttr);
        self::assertTrue($caps->stat);
        self::assertFalse($caps->onFinish, 'beanstalkd 无结果回传通道');
        self::assertSame('delay,priority,tube,ttr,stat', $caps->describe());
    }

    public function testPutRejectsOnFinishCapabilityMismatch(): void
    {
        $this->expectException(UnsupportedCapabilityException::class);
        $this->expectExceptionMessage('onFinish');
        $this->queue->put(new FooTask('x'), new PutOptions(onFinish: static function (): void {
        }));
    }

    public function testPutFailsFastWhenProcessorNotFound(): void
    {
        $queue = $this->createQueue(null);

        $this->expectException(TaskProcessorNotFoundException::class);
        $queue->put(new OrphanTask());
    }

    private function createQueue(?FooTaskProcessor $processor): BeanstalkQueue
    {
        $queue = new BeanstalkQueue($this->host, $this->port, $this->tube);
        $queue->setContainer($this->createContainer($processor));
        $queue->setLogger(new NullLogger());
        if (null !== $processor) {
            $queue->registerProcessor(FooTask::class, $processor);
        }

        return $queue;
    }

    private function createContainer(?FooTaskProcessor $processor): ContainerInterface
    {
        return new class($processor) implements ContainerInterface {
            public function __construct(private readonly ?FooTaskProcessor $processor)
            {
            }

            public function get(string $id): mixed
            {
                return $this->processor;
            }

            public function has(string $id): bool
            {
                return null !== $this->processor;
            }
        };
    }
}
