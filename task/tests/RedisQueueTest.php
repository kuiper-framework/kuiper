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
use kuiper\task\exception\TaskProcessorNotFoundException;
use kuiper\task\exception\UnsupportedCapabilityException;
use kuiper\task\fixture\FooTask;
use kuiper\task\fixture\FooTaskProcessor;
use kuiper\task\fixture\OrphanTask;
use kuiper\task\fixture\RecordingEventDispatcher;
use kuiper\task\redis\RedisQueue;
use kuiper\task\support\Wait;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\NullLogger;

/**
 * redis 驱动集成测试：跑真实 redis（127.0.0.1:6379，可用 env
 * KUIPER_TEST_REDIS_HOST / _PORT 覆盖；连不上整类 skip，对照
 * BeanstalkQueueTest / DbQueueTest 的可用性探测方式）.
 *
 * 每个用例使用独立随机键前缀，互不污染；延迟搬运 / 抢占 / 回收的
 * 并发安全用双连接顺序验证 + pcntl_fork 双进程并发消费验证
 * （Lua 脚本 ZREM 先到先得语义）.
 *
 * 无 redis 扩展时整类 skip（setUp 前的 \Redis 实例化即 fatal，TODO #59）。
 */
#[RequiresPhpExtension('redis')]
class RedisQueueTest extends TestCase
{
    private const DEFAULT_HOST = '127.0.0.1';

    private const DEFAULT_PORT = 6379;

    private string $host;

    private int $port;

    private string $prefix;

    /**
     * 可变时钟：当前 unix 秒（测试注入 {@see RedisQueue} 的 clock 缝）.
     */
    private int $now;

    /**
     * 队列连接（fork 双进程用例后可能被子进程退出破坏，tearDown 用独立连接清理）.
     */
    private \Redis $redis;

    private FooTaskProcessor $processor;

    private RedisQueue $queue;

    protected function setUp(): void
    {
        @unlink($this->resultsFile('two-workers'));
        @unlink($this->resultsFile('two-movers'));
        $this->host = (string) (getenv('KUIPER_TEST_REDIS_HOST') ?: self::DEFAULT_HOST);
        $this->port = (int) (getenv('KUIPER_TEST_REDIS_PORT') ?: self::DEFAULT_PORT);
        try {
            $probe = $this->newRedis();
            $probe->ping();
        } catch (\RedisException $e) {
            $this->markTestSkipped("redis 不可用（{$this->host}:{$this->port}）：{$e->getMessage()}");
        }

        $this->prefix = 'kuiper-task-test-'.bin2hex(random_bytes(4)).':';
        $this->now = 1700000000;
        $this->redis = $probe;
        $this->processor = new FooTaskProcessor();
        $this->queue = $this->createQueue($this->processor);
    }

    protected function tearDown(): void
    {
        // setUp 探测失败走 markTestSkipped 时 $prefix 未赋值（skipped 用例仍跑
        // tearDown）——isset 对未初始化 typed property 返回 false 而不报错，
        // 据此跳过清理；不依赖下方 newRedis() 抛 RedisException 短路（形态脆弱）
        if (!isset($this->prefix)) {
            return;
        }
        // 子进程退出（SIGKILL 后内核关继承的 socket）可能破坏共享 TCP 连接，
        // 清理固定用独立连接；键按前缀 SCAN 删除
        try {
            $redis = $this->newRedis();
            $iterator = null;
            while (false !== ($keys = $redis->scan($iterator, $this->prefix.'*', 100))) {
                if ([] !== $keys) {
                    $redis->del(...$keys);
                }
            }
            $redis->close();
        } catch (\RedisException) {
            // 清理失败不影响测试结果（测试键带随机前缀，不污染其他数据）
        }
    }

    public function testPutAndConsumeRoundTrip(): void
    {
        $handle = $this->queue->put(new FooTask('hello'));

        self::assertNotSame('', $handle->getId(), 'TaskHandle 持有 INCR 自增 id');
        $processed = $this->queue->consume();
        self::assertSame(1, $processed);
        self::assertCount(1, $this->processor->processed);
        self::assertSame('hello', $this->processor->processed[0]->arg);
        // 成功 ack：ready/processing/index 无残留，再次 consume 空转返回 0
        self::assertSame(0, $this->redis->lLen($this->readyKey('default')));
        self::assertSame(0, $this->redis->zCard($this->processingKey('default')));
        self::assertFalse($this->redis->hExists($this->prefix.'index', $handle->getId()), '成功任务从 index 删除');
        self::assertSame(0, $this->queue->consume());
    }

    public function testPutMemberIsPrefixedSerializedTaskDto(): void
    {
        $handle = $this->queue->put(new FooTask('dto'), new PutOptions(ttr: 120));

        $member = $this->redis->lIndex($this->readyKey('default'), -1);
        self::assertIsString($member);
        $parts = explode(':', $member, 8);
        self::assertCount(8, $parts, 'member 是 7 段元数据前缀 + payload');
        self::assertSame($handle->getId(), $parts[0], 'member 首段是任务 id（与 TaskHandle 同源）');
        self::assertSame('120', $parts[1], '第二段是 ttr');
        self::assertSame('0:0:0:0:0', implode(':', \array_slice($parts, 2, 5)), '初始计数全 0');
        $task = unserialize($parts[7], ['allowed_classes' => true]);
        self::assertInstanceOf(FooTask::class, $task, 'payload 是 serialize 强类型任务 DTO（与 file/beanstalkd/db 同源）');
        self::assertSame('dto', $task->arg);
    }

    public function testPutDelayGoesToDelayedZSet(): void
    {
        $this->queue->put(new FooTask('later'), new PutOptions(delay: 30));

        self::assertSame(0, $this->redis->lLen($this->readyKey('default')), 'delay 任务不进 ready');
        $members = $this->redis->zRange($this->delayedKey('default'), 0, -1);
        self::assertCount(1, $members);
        $score = $this->redis->zScore($this->delayedKey('default'), $members[0]);
        self::assertSame($this->now + 30, (int) $score, 'delayed ZSET score = 到期时间戳（now + delay）');
    }

    public function testDelayedTaskNotConsumableBeforeDue(): void
    {
        $this->queue->put(new FooTask('wait'), new PutOptions(delay: 60));

        self::assertSame(0, $this->queue->consume(), '未到期任务不被消费');
        self::assertSame([], $this->processor->processed);
        self::assertSame(1, $this->redis->zCard($this->delayedKey('default')), '任务留在 delayed');
    }

    public function testDelayedTaskMovedAndConsumedAfterDue(): void
    {
        $this->queue->put(new FooTask('due'), new PutOptions(delay: 30));

        $this->now += 30;
        self::assertSame(1, $this->queue->consume(), '到期后搬运 ready 并消费');
        self::assertCount(1, $this->processor->processed);
        self::assertSame(0, $this->redis->zCard($this->delayedKey('default')), '任务搬出 delayed');
    }

    public function testMoveDelayedOnlyTransfersDueTasks(): void
    {
        $this->queue->put(new FooTask('a'), new PutOptions(delay: 10));
        $this->queue->put(new FooTask('b'), new PutOptions(delay: 20));
        $this->queue->put(new FooTask('c'), new PutOptions(delay: 0));
        self::assertSame(1, $this->redis->lLen($this->readyKey('default')), '无 delay 的直接进 ready');

        $this->now += 15;
        self::assertSame(1, $this->queue->moveDelayed(), '只搬运已到期的任务');
        self::assertSame(2, $this->redis->lLen($this->readyKey('default')));
        self::assertSame(1, $this->redis->zCard($this->delayedKey('default')), '未到期任务留在 delayed');
    }

    public function testPutWithPriorityFailsFast(): void
    {
        $this->expectException(UnsupportedCapabilityException::class);
        $this->expectExceptionMessage('does not support "priority"');

        $this->queue->put(new FooTask('x'), new PutOptions(priority: 10));
    }

    public function testPutWithOnFinishFailsFast(): void
    {
        $this->expectException(UnsupportedCapabilityException::class);
        $this->expectExceptionMessage('does not support "onFinish"');

        $this->queue->put(new FooTask('x'), new PutOptions(onFinish: static function (): void {}));
    }

    public function testPutWithoutProcessorFailsFast(): void
    {
        $this->expectException(TaskProcessorNotFoundException::class);

        $this->queue->put(new OrphanTask());
    }

    public function testCapabilitiesDeclaration(): void
    {
        $caps = $this->queue->capabilities();

        self::assertTrue($caps->delay);
        self::assertFalse($caps->priority, 'priority 为 ✗（评估矩阵结论：redis 上代价高，Laravel 亦未支持）');
        self::assertTrue($caps->tube);
        self::assertTrue($caps->ttr);
        self::assertTrue($caps->stat);
        self::assertFalse($caps->onFinish);
    }

    public function testRetryExceptionRetriesWithBackoff(): void
    {
        $queue = $this->createQueue(new class implements ProcessorInterface {
            public function process(TaskInterface $task)
            {
                throw new RetryException(delay: 15, maxRetries: 2);
            }
        });
        $handle = $queue->put(new FooTask('retry'));
        $entry = $this->indexEntry($handle->getId());
        self::assertNotNull($entry);

        self::assertSame(0, $queue->consume(), '重试不视为成功处理');
        // 退避重投：delayed ZSET、score = now + 15、attempts +1
        $members = $this->redis->zRange($this->delayedKey('default'), 0, -1);
        self::assertCount(1, $members, 'RetryException 任务重投 delayed');
        $score = $this->redis->zScore($this->delayedKey('default'), $members[0]);
        self::assertSame($this->now + 15, (int) $score, '重投按退避 delay 推进到期时间');
        $parts = explode(':', (string) $members[0], 8);
        self::assertSame('1', $parts[2], 'attempts +1');
        self::assertSame($handle->getId(), $parts[0], '重投保持原任务 id');
        $updated = $this->redis->hGet($this->prefix.'index', $handle->getId());
        self::assertIsString($updated);
        self::assertStringEndsWith("\0".$members[0], $updated, 'index 同步更新为新 member');

        // 未到期不重投消费；到期后重试（第二次 RetryException：attempts 1 <= max 2 → 再重投）
        $this->now += 15;
        self::assertSame(0, $queue->consume());
        $members = $this->redis->zRange($this->delayedKey('default'), 0, -1);
        $parts = explode(':', (string) $members[0], 8);
        self::assertSame('2', $parts[2], '第二次重试 attempts = 2');

        // 第三次失败：attempts 2 > max 2? 否 → 继续重投
        // （attempts > maxRetries 才 buried：maxRetries=N 总运行 N+2 次，对齐 job-queue 现网语义）
        $this->now += 15;
        self::assertSame(0, $queue->consume());
        $members = $this->redis->zRange($this->delayedKey('default'), 0, -1);
        $parts = explode(':', (string) $members[0], 8);
        self::assertSame('3', $parts[2], '第三次重试 attempts = 3');

        // 第四次失败：attempts 3 > max 2 → 超限 buried
        $this->now += 15;
        self::assertSame(0, $queue->consume());
        self::assertSame(0, $this->redis->zCard($this->delayedKey('default')));
        self::assertSame(1, $this->redis->zCard($this->buriedKey('default')), '超限 buried');
    }

    public function testRetryZeroMaxRetriesStillRunsTwice(): void
    {
        $queue = $this->createQueue(new class implements ProcessorInterface {
            public function process(TaskInterface $task)
            {
                throw new RetryException(delay: 15, maxRetries: 0);
            }
        });
        $queue->put(new FooTask('retry'));

        // 第 1 次消费：attempts=0 > maxRetries=0? 否 → 仍重投 delayed（N=0 总运行 N+2=2 次）
        self::assertSame(0, $queue->consume(), 'maxRetries=0 首次失败仍重投一次');
        self::assertSame(1, $this->redis->zCard($this->delayedKey('default')));

        // 到期后第 2 次消费：attempts=1 > 0 → 超限 buried
        $this->now += 15;
        self::assertSame(0, $queue->consume());
        self::assertSame(0, $this->redis->zCard($this->delayedKey('default')));
        self::assertSame(1, $this->redis->zCard($this->buriedKey('default')), 'attempts > maxRetries=0 后停止重试');
    }

    public function testRetryOneMaxRetriesRunsThreeTimes(): void
    {
        $queue = $this->createQueue(new class implements ProcessorInterface {
            public function process(TaskInterface $task)
            {
                throw new RetryException(delay: 15, maxRetries: 1);
            }
        });
        $queue->put(new FooTask('retry'));

        // 第 1、2 次消费均未超限（attempts 0/1 均 <= 1）→ 两次重投
        self::assertSame(0, $queue->consume());
        $this->now += 15;
        self::assertSame(0, $queue->consume());
        $members = $this->redis->zRange($this->delayedKey('default'), 0, -1);
        $parts = explode(':', (string) $members[0], 8);
        self::assertSame('2', $parts[2], 'attempts = 2');

        // 第 3 次消费：attempts=2 > maxRetries=1 → 超限 buried（N=1 总运行 N+2=3 次）
        $this->now += 15;
        self::assertSame(0, $queue->consume());
        self::assertSame(0, $this->redis->zCard($this->delayedKey('default')));
        self::assertSame(1, $this->redis->zCard($this->buriedKey('default')), 'attempts > maxRetries=1 后停止重试');
    }

    public function testNormalExceptionBuried(): void
    {
        $queue = $this->createQueue(new class implements ProcessorInterface {
            public function process(TaskInterface $task)
            {
                throw new \RuntimeException('poison');
            }
        });
        $handle = $queue->put(new FooTask('fail'));

        self::assertSame(0, $queue->consume());
        $members = $this->redis->zRange($this->buriedKey('default'), 0, -1);
        self::assertCount(1, $members, '未声明重试的处理失败 bury（毒任务兜底）');
        $parts = explode(':', (string) $members[0], 8);
        self::assertSame($handle->getId(), $parts[0]);
        self::assertSame('1', $parts[5], 'buries +1');
        self::assertSame(0, $this->redis->zCard($this->processingKey('default')), '任务移出 processing');
    }

    public function testLifecycleEventsDispatchedAtDisposalPoints(): void
    {
        // 四个处置点（成功 / RetryException 退避重投 / 重试超限 bury /
        // 普通异常 bury）都派发生命周期事件，与 file / beanstalkd / db
        // 驱动统一（对照 DbQueueTest 同名用例）
        $queue = null;
        $dispatcher = new RecordingEventDispatcher(static function (TaskEvent $event) use (&$queue): void {
            $queue->dispatch($event);
        });
        $failing = new class implements ProcessorInterface {
            public bool $retryable = false;

            public function process(TaskInterface $task)
            {
                if ($this->retryable) {
                    throw new RetryException(delay: 0, maxRetries: 0);
                }
                throw new \RuntimeException('boom');
            }
        };
        $queue = $this->createQueueWithBus($dispatcher, $failing);

        // ① 成功：TaskProcessedEvent（ack 落地后）
        $queue->put(new FooTask('ok'));
        self::assertSame(1, $queue->consume());
        /** @var list<TaskProcessedEvent> $processed */
        $processed = $dispatcher->eventsOfType(TaskProcessedEvent::class);
        self::assertCount(1, $processed);
        self::assertSame('redis', $processed[0]->driver);
        self::assertInstanceOf(FooTask::class, $processed[0]->task);
        self::assertNotSame('', $processed[0]->taskId, 'taskId 是队列侧 INCR id');

        // ② RetryException 未超限（maxRetries=0、attempts=0）：DISPOSITION_RETRY
        $queue->put(new OrphanTask());
        $failing->retryable = true;
        self::assertSame(0, $queue->consume());
        // ③ 下一轮 attempts=1 > maxRetries=0：DISPOSITION_BURIED
        self::assertSame(0, $queue->consume());

        // ④ 普通异常：DISPOSITION_BURIED
        $queue->put(new OrphanTask());
        $failing->retryable = false;
        self::assertSame(0, $queue->consume());

        /** @var list<TaskFailedEvent> $failed */
        $failed = $dispatcher->eventsOfType(TaskFailedEvent::class);
        self::assertCount(3, $failed, '四个处置点派发三次失败事件');
        self::assertSame(TaskFailedEvent::DISPOSITION_RETRY, $failed[0]->disposition);
        self::assertSame(TaskFailedEvent::DISPOSITION_BURIED, $failed[1]->disposition);
        self::assertSame(TaskFailedEvent::DISPOSITION_BURIED, $failed[2]->disposition);
        self::assertSame('boom', $failed[2]->throwable->getMessage());
        self::assertSame('redis', $failed[0]->driver);
    }

    public function testPoisonPayloadBuried(): void
    {
        // 手工投递一个 payload 段无法反序列化的毒 member（模拟队列数据损坏）
        $this->redis->lPush($this->readyKey('default'), '9:60:0:0:0:0:0:broken-serialize-data');

        self::assertSame(0, $this->queue->consume());
        $members = $this->redis->zRange($this->buriedKey('default'), 0, -1);
        self::assertCount(1, $members, '毒 payload bury 保留现场');
        self::assertStringEndsWith('broken-serialize-data', (string) $members[0], 'payload 原样保留可排查');
    }

    public function testStatLifecycle(): void
    {
        $queue = $this->createQueue(new class implements ProcessorInterface {
            public function process(TaskInterface $task)
            {
                throw new \RuntimeException('boom');
            }
        });
        // ready 态
        $handle = $queue->put(new FooTask('stat'), new PutOptions(ttr: 90));
        $stat = $queue->stat($handle);
        self::assertNotNull($stat);
        self::assertSame('ready', $stat->getState());
        self::assertSame('default', $stat->getTube());
        self::assertSame(90, $stat->getTtr());
        self::assertSame(1024, $stat->getPriority(), 'priority 能力 ✗，恒报驱动默认 1024');
        self::assertSame(0, $stat->getReserves());

        // delayed 态
        $handle2 = $queue->put(new FooTask('later'), new PutOptions(delay: 30));
        $stat2 = $queue->stat($handle2);
        self::assertNotNull($stat2);
        self::assertSame('delayed', $stat2->getState());

        // reserved 态（消费中被另一消费者持有）+ reserves 计数
        self::assertSame(0, $queue->consume()); // 'stat' 失败 bury；'later' 留 delayed
        $stat1After = $queue->stat($handle);
        self::assertNotNull($stat1After);
        self::assertSame('buried', $stat1After->getState());
        self::assertSame(1, $stat1After->getBuries());
        self::assertSame(1, $stat1After->getReserves(), 'reserve 一次计数 +1');
        self::assertSame(0, $stat1After->getReleases(), '普通失败不推进 releases（attempts）');

        // 不存在的 id → null
        self::assertNull($queue->stat(new TaskHandle('999999999')));
    }

    public function testStatReturnsNullAfterSuccess(): void
    {
        $handle = $this->queue->put(new FooTask('done'));
        $this->queue->consume();

        self::assertNull($this->queue->stat($handle), '成功消费的任务已删除，stat 返回 null');
    }

    public function testReclaimExpiredLeases(): void
    {
        $queue = $this->createQueue(new class implements ProcessorInterface {
            public function process(TaskInterface $task)
            {
                return null;
            }
        });
        $handle = $queue->put(new FooTask('crashed'), new PutOptions(ttr: 60));
        // 模拟另一消费者 reserve 后崩溃：任务在 processing、租约 score = now + 60
        $entry = $this->indexEntry($handle->getId());
        self::assertNotNull($entry);
        $member = substr($entry, strpos($entry, "\0") + 1);
        self::assertIsString($this->redis->rPop($this->readyKey('default')));
        $this->redis->zAdd($this->processingKey('default'), $this->now + 60, $member);

        // 未到期：回收无动作
        self::assertSame(0, $queue->reclaimExpiredLeases());
        self::assertSame(1, $this->redis->zCard($this->processingKey('default')));

        // 到期：回滚 ready、timeouts +1、index 同步新 member
        $this->now += 60;
        self::assertSame(1, $queue->reclaimExpiredLeases());
        self::assertSame(0, $this->redis->zCard($this->processingKey('default')));
        self::assertSame(1, $this->redis->lLen($this->readyKey('default')));
        $updated = $this->redis->hGet($this->prefix.'index', $handle->getId());
        self::assertIsString($updated);
        $parts = explode(':', substr($updated, strpos($updated, "\0") + 1), 8);
        self::assertSame('1', $parts[4], '回收推进 timeouts 计数');

        // 回收后的任务重新可消费（此时 ttr 早已超期不会再被回收）
        self::assertSame(1, $queue->consume());
        self::assertSame(0, $this->redis->lLen($this->readyKey('default')), '回收回滚的任务被正常消费');
        self::assertSame(0, $this->redis->zCard($this->processingKey('default')), '消费成功 ack 无残留');
    }

    public function testStatAndConsumeAfterLeaseReclaim(): void
    {
        // reserve 后超租约：stat 应报 ready（回收后）而非 reserved
        $queue = $this->createQueue(new class implements ProcessorInterface {
            public function process(TaskInterface $task)
            {
                return null;
            }
        });
        $handle = $queue->put(new FooTask('slow'), new PutOptions(ttr: 30));
        $entry = $this->indexEntry($handle->getId());
        self::assertNotNull($entry);
        $member = substr($entry, strpos($entry, "\0") + 1);
        $this->redis->rPop($this->readyKey('default'));
        $this->redis->zAdd($this->processingKey('default'), $this->now + 30, $member);

        $stat = $queue->stat($handle);
        self::assertNotNull($stat);
        self::assertSame('reserved', $stat->getState(), 'processing 结构映射 reserved');

        $this->now += 30;
        $queue->reclaimExpiredLeases();
        $stat = $queue->stat($handle);
        self::assertNotNull($stat);
        self::assertSame('ready', $stat->getState(), '回收后回 ready');
        self::assertSame(1, $stat->getTimeouts());
    }

    public function testTubeIsolationAndMultiTubeConsume(): void
    {
        $tubes = ['default', 'important'];
        $queue = $this->createQueue($this->processor, $tubes);
        $queue->put(new FooTask('a'), new PutOptions(tube: 'important'));
        $queue->put(new FooTask('b'), new PutOptions(tube: 'important'));
        $queue->put(new FooTask('c')); // default tube（占位映射列表首项）

        self::assertSame(1, $this->redis->lLen($this->readyKey('default')));
        self::assertSame(2, $this->redis->lLen($this->readyKey('important')), 'tube 按 key 隔离');

        self::assertSame(3, $queue->consume(), '多 tube 依次消费');
        self::assertCount(3, $this->processor->processed);
    }

    public function testConsumeOnlyConfiguredTubes(): void
    {
        // 只消费 important：default tube 的任务不被本消费者处理
        $queue = $this->createQueue($this->processor, ['important']);
        $queue->put(new FooTask('only-important'), new PutOptions(tube: 'important'));
        $queue->put(new FooTask('other-tube'), new PutOptions(tube: 'other'));

        self::assertSame(1, $queue->consume());
        self::assertCount(1, $this->processor->processed);
        self::assertSame('only-important', $this->processor->processed[0]->arg);
        self::assertSame(1, $this->redis->lLen($this->readyKey('other')), '未配置的 tube 不被消费');
    }

    public function testKickMovesBuriedBackToReady(): void
    {
        $queue = $this->createQueue(new class implements ProcessorInterface {
            public function process(TaskInterface $task)
            {
                throw new \RuntimeException('poison');
            }
        });
        $handle = $queue->put(new FooTask('kicked'));
        $queue->consume();
        $stat = $queue->stat($handle);
        self::assertNotNull($stat);
        self::assertSame('buried', $stat->getState());

        self::assertTrue($queue->kick($handle), 'kick 把 buried 任务踢回 ready');
        $stat = $queue->stat($handle);
        self::assertNotNull($stat);
        self::assertSame('ready', $stat->getState());
        self::assertSame(1, $stat->getKicks(), 'kick 计数保留');
        self::assertNull($queue->stat(new TaskHandle('999999999')));
        self::assertFalse($queue->kick(new TaskHandle('999999999')), '不存在的任务 kick 返回 false');
        // kick 后重新参与抢占：毒处理器再次失败 → 第二次 buried（buries=2）
        self::assertSame(0, $queue->consume());
        $stat = $queue->stat($handle);
        self::assertNotNull($stat);
        self::assertSame(2, $stat->getReserves());
        self::assertSame(2, $stat->getBuries());
    }

    public function testPurgeBuriedDeletesOnlyExpired(): void
    {
        $queue = $this->createQueue(new class implements ProcessorInterface {
            public function process(TaskInterface $task)
            {
                throw new \RuntimeException('poison');
            }
        });
        $old = $queue->put(new FooTask('old-buried'));
        $queue->consume();
        // 最早埋的任务回拨 8 天（超出保留窗口）
        $entry = $this->indexEntry($old->getId());
        self::assertNotNull($entry);
        $member = substr($entry, strpos($entry, "\0") + 1);
        $this->redis->zAdd($this->buriedKey('default'), $this->now - 8 * 86400, $member);
        $fresh = $queue->put(new FooTask('fresh-buried'));
        $queue->consume();

        self::assertSame(1, $queue->countBuried(7), 'dry-run 计数只含过保留期的任务');
        self::assertSame(1, $queue->purgeBuried(7));
        self::assertSame(0, $queue->countBuried(7));
        self::assertNull($queue->stat($old), '过保留期的任务已清理（stat null）');
        self::assertNotNull($queue->stat($fresh), '保留期内的任务保留');
    }

    /**
     * 双连接并发搬运原子性：A 先搬走全部到期任务后，B 一条也搬不走
     * （搬运脚本 ZREM 先到先得，同一任务绝不重复入队）.
     */
    public function testConcurrentMoveDelayedIsAtomicAcrossConnections(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            $this->queue->put(new FooTask('due-'.$i), new PutOptions(delay: 10));
        }
        $this->now += 10;
        $queueA = $this->createQueue($this->processor, ['default'], $this->newRedis());
        $queueB = $this->createQueue($this->processor, ['default'], $this->newRedis());

        self::assertSame(5, $queueA->moveDelayed(), 'A 搬走全部到期任务');
        self::assertSame(0, $queueB->moveDelayed(), 'B 无任务可搬（ZREM 所有权判定）');
        self::assertSame(5, $this->redis->lLen($this->readyKey('default')), 'ready 恰好 5 条（无重复入队）');
    }

    /**
     * 双进程并发搬运：两个 fork 子进程各自独立连接同时搬运，总搬运数
     * 等于投递数（每条任务恰好被一个进程搬运）.
     */
    public function testTwoWorkersMoveDelayedWithoutDuplication(): void
    {
        if (!\function_exists('pcntl_fork')) {
            $this->markTestSkipped('ext-pcntl 不可用：跳过双进程并发搬运验证');
        }
        for ($i = 0; $i < 10; ++$i) {
            $this->queue->put(new FooTask('due-'.$i), new PutOptions(delay: 5));
        }
        $this->now += 5;
        $resultsFile = $this->resultsFile('two-movers');

        $children = [];
        for ($w = 0; $w < 2; ++$w) {
            $pid = pcntl_fork();
            if (-1 === $pid) {
                $this->markTestSkipped('pcntl_fork 失败：跳过双进程并发搬运验证');
            }
            if (0 === $pid) {
                // 子进程：独立连接 + 独立队列实例（连接不得跨 fork 共享）
                try {
                    $queue = $this->createQueue(null, ['default'], $this->newRedis());
                    $moved = $queue->moveDelayed();
                    while (0 !== ($more = $queue->moveDelayed())) {
                        $moved += $more;
                    }
                    file_put_contents($resultsFile, $moved."\n", FILE_APPEND | LOCK_EX);
                    posix_kill(getmypid(), SIGKILL);
                } catch (\Throwable) {
                    exit(1);
                }
            }
            $children[] = $pid;
        }

        foreach ($children as $pid) {
            // 有界等待：pcntl_waitpid() 默认阻塞，子进程卡住时就是无限等待
            [$exited, $status] = Wait::childExit($pid, 15.0);
            $ok = $exited && (pcntl_wifsignaled($status) ? SIGKILL === pcntl_wtermsig($status)
                : (pcntl_wifexited($status) && 0 === pcntl_wexitstatus($status)));
            self::assertTrue($ok, '子进程搬运正常退出');
        }

        $total = array_sum(array_map('intval', file($resultsFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []));
        self::assertSame(10, $total, '两进程并发搬运：每条任务恰好被搬运一次（无重复）');
        self::assertSame(10, $this->redis->lLen($this->readyKey('default')));
    }

    /**
     * 双进程并发消费：pcntl_fork 两个子进程各自独立连接并发抢占
     * 10 条任务，验证无重复无遗漏（reserve 脚本原子抢占，多实例消费安全）.
     */
    public function testTwoWorkersConsumeWithoutDuplication(): void
    {
        if (!\function_exists('pcntl_fork')) {
            $this->markTestSkipped('ext-pcntl 不可用：跳过双进程并发消费验证');
        }
        for ($i = 0; $i < 10; ++$i) {
            $this->queue->put(new FooTask('job-'.$i));
        }
        $resultsFile = $this->resultsFile('two-workers');

        $children = [];
        for ($w = 0; $w < 2; ++$w) {
            $pid = pcntl_fork();
            if (-1 === $pid) {
                $this->markTestSkipped('pcntl_fork 失败：跳过双进程并发消费验证');
            }
            if (0 === $pid) {
                // 子进程：独立连接 + 独立队列实例（连接不得跨 fork 共享）
                try {
                    $processor = new class($resultsFile) implements ProcessorInterface {
                        public function __construct(private readonly string $file)
                        {
                        }

                        public function process(TaskInterface $task)
                        {
                            \assert($task instanceof FooTask);
                            file_put_contents($this->file, $task->arg."\n", FILE_APPEND | LOCK_EX);

                            return null;
                        }
                    };
                    $queue = $this->createQueue($processor);
                    $queue->consume();
                    // SIGKILL 退出：普通 exit 会析构继承自父进程的共享 socket
                    // （向 redis 服务器发连接关闭），破坏父进程的连接
                    posix_kill(getmypid(), SIGKILL);
                } catch (\Throwable) {
                    exit(1);
                }
            }
            $children[] = $pid;
        }

        foreach ($children as $pid) {
            // 有界等待：pcntl_waitpid() 默认阻塞，子进程卡住时就是无限等待
            [$exited, $status] = Wait::childExit($pid, 15.0);
            $ok = $exited && (pcntl_wifsignaled($status) ? SIGKILL === pcntl_wtermsig($status)
                : (pcntl_wifexited($status) && 0 === pcntl_wexitstatus($status)));
            self::assertTrue($ok, '子进程消费正常退出');
        }

        $results = file($resultsFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        sort($results);
        $expected = [];
        for ($i = 0; $i < 10; ++$i) {
            $expected[] = 'job-'.$i;
        }
        self::assertSame($expected, $results, '双进程并发抢占：每条任务恰好处理一次（无重复无遗漏）');
    }

    public function testTaskIdAndEventContext(): void
    {
        $resultsFile = $this->resultsFile('event');
        $queue = $this->createQueue(new class($resultsFile) implements ProcessorInterface {
            public function __construct(private readonly string $file)
            {
            }

            public function process(TaskInterface $task)
            {
                file_put_contents($this->file, $task->getTaskId()."\n");

                return null;
            }
        });
        $handle = $queue->put(new FooTask('event'));
        $queue->consume();

        $recorded = trim((string) file_get_contents($resultsFile));
        self::assertSame($handle->getId(), $recorded, 'TaskEvent taskId 与 TaskHandle 同源（INCR id）');
    }

    /* ------------------------------------------------------------
     * 工具方法
     * ---------------------------------------------------------- */

    private function newRedis(): \Redis
    {
        $redis = new \Redis();
        $connected = $redis->connect($this->host, $this->port, 2.0);
        if (!$connected) {
            throw new \RedisException("cannot connect {$this->host}:{$this->port}");
        }

        return $redis;
    }

    private function createQueue(?ProcessorInterface $processor = null, array $tubes = ['default'], ?\Redis $redis = null): RedisQueue
    {
        $queue = new RedisQueue(
            $redis ?? $this->newRedis(),
            $this->prefix,
            $tubes,
            fn (): int => $this->now,
        );
        $queue->setLogger(new NullLogger());
        if (null !== $processor) {
            $queue->registerProcessor(FooTask::class, $processor);
        }

        return $queue;
    }

    /**
     * 生命周期事件测试用队列：容器把事件总线指到 $dispatcher
     * （TaskEvent 经总线转发回队列分发，模拟 TaskEventListener 桥接）；
     * FooTask 走 FooTaskProcessor（成功场景），OrphanTask 走 $processor（失败场景）.
     */
    private function createQueueWithBus(RecordingEventDispatcher $dispatcher, ProcessorInterface $processor): RedisQueue
    {
        $queue = new RedisQueue($this->newRedis(), $this->prefix, ['default'], fn (): int => $this->now);
        $queue->setContainer(new class($dispatcher, $processor) implements ContainerInterface {
            public function __construct(
                private readonly RecordingEventDispatcher $dispatcher,
                private readonly ProcessorInterface $processor,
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
                return true;
            }
        });
        $queue->setLogger(new NullLogger());
        $queue->registerProcessor(FooTask::class, new FooTaskProcessor());
        $queue->registerProcessor(OrphanTask::class, $processor);

        return $queue;
    }

    private function readyKey(string $tube): string
    {
        return $this->prefix.'ready:'.$tube;
    }

    private function delayedKey(string $tube): string
    {
        return $this->prefix.'delayed:'.$tube;
    }

    private function processingKey(string $tube): string
    {
        return $this->prefix.'processing:'.$tube;
    }

    private function buriedKey(string $tube): string
    {
        return $this->prefix.'buried:'.$tube;
    }

    /**
     * 读 index 登记的 `{tube}\0{member}` 条目.
     */
    private function indexEntry(string $id): ?string
    {
        $entry = $this->redis->hGet($this->prefix.'index', $id);

        return \is_string($entry) && '' !== $entry ? $entry : null;
    }

    private function resultsFile(string $suffix): string
    {
        return sys_get_temp_dir().'/kuiper-task-redis-test-'.$suffix.'.txt';
    }
}
