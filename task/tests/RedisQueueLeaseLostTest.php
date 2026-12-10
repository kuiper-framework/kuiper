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

use kuiper\task\exception\RetryException;
use kuiper\task\fixture\FooTask;
use kuiper\task\redis\RedisQueue;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * redis 租约丢失（处理耗时 > ttr）回归测试：跑真实 redis
 * （127.0.0.1:6379，env KUIPER_TEST_REDIS_HOST / _PORT 可覆盖），
 * 服务不可用整类 skip.
 *
 * 触发条件：处理期间租约到期，LUA_RECLAIM 把任务从 processing 摘走
 * （回 ready、timeouts+1），此后按 member 的失败处置脚本（LUA_RETRY /
 * LUA_BURY）里 `ZREM processing` 返回 0：
 *  - 修复前：返回值被完全忽略 → 不重投、不 buried、attempts 不推进 →
 *    同一毒任务无限重跑、maxRetries 永不触发；
 *  - 修复后：retry()/bury() 检查返回值，为 0 时按 id（index HASH）重新
 *    定位任务当前所在结构并覆盖写回 delayed / buried，计数照常推进
 *    （对齐 db 驱动 requeue() 无条件 UPDATE 的语义）.
 *
 * 无 redis 扩展时整类 skip（setUp 前的 \Redis 实例化即 fatal，TODO #59）。
 */
#[RequiresPhpExtension('redis')]
class RedisQueueLeaseLostTest extends TestCase
{
    private const DEFAULT_HOST = '127.0.0.1';

    private const DEFAULT_PORT = 6379;

    private string $prefix;

    /**
     * 可变时钟：当前 unix 秒（注入 {@see RedisQueue} 的 clock 缝）.
     */
    private int $now;

    private \Redis $redis;

    private RecordingRedisLeaseLogger $logger;

    private ?RedisQueue $queue = null;

    /**
     * 处理器运行次数：consume 的 shouldStop 兜底——租约丢失处置被丢弃时
     * （修复前）任务会留在 ready 被反复重新 reserve，不设上限会死循环.
     */
    private int $runs = 0;

    protected function setUp(): void
    {
        // 探测在先（host/port 用局部变量）：markTestSkipped 抛异常中断 setUp 后
        // PHPUnit 对 skipped 用例仍会执行 tearDown——探测通过前不得给任何 typed
        // property 赋值，否则 tearDown 里访问未初始化属性是 \Error（catch 兜不住
        // \Error），skip 会以 ERROR 收场（TODO #59 形态差异，CI 6 job 快速失败根因）
        $host = (string) (getenv('KUIPER_TEST_REDIS_HOST') ?: self::DEFAULT_HOST);
        $port = (int) (getenv('KUIPER_TEST_REDIS_PORT') ?: self::DEFAULT_PORT);
        try {
            $redis = new \Redis();
            if (!$redis->connect($host, $port, 2.0)) {
                throw new \RedisException("cannot connect {$host}:{$port}");
            }
            $redis->ping();
        } catch (\RedisException $e) {
            $this->markTestSkipped("redis 不可用（{$host}:{$port}）：{$e->getMessage()}");
        }

        $this->redis = $redis;
        $this->prefix = 'kuiper-task-lease-'.bin2hex(random_bytes(4)).':';
        $this->now = 1700000000;
        $this->logger = new RecordingRedisLeaseLogger();
        $this->queue = null;
        $this->runs = 0;
    }

    protected function tearDown(): void
    {
        // setUp 探测失败走 markTestSkipped 时属性未赋值（skipped 用例仍跑
        // tearDown）——isset 对未初始化 typed property 返回 false 而不报错，
        // 据此跳过清理（与 BeanstalkQueueMultiInstanceStatTest 等同批守卫一致）
        if (!isset($this->redis, $this->prefix)) {
            return;
        }
        try {
            $iterator = null;
            while (false !== ($keys = $this->redis->scan($iterator, $this->prefix.'*', 100))) {
                if ([] !== $keys) {
                    $this->redis->del(...$keys);
                }
            }
        } catch (\RedisException) {
            // 清理失败不影响测试结果（测试键带随机前缀）
        }
    }

    public function testRetryAfterLeaseLostRelocatesTaskAndAdvancesAttempts(): void
    {
        $queue = $this->createQueue($this->processor(function (): void {
            $this->expireLeaseAndReclaim();

            throw new RetryException(60, 3);
        }));
        $handle = $queue->put(new FooTask('slow'), new PutOptions(ttr: 60));

        // 修复前：LUA_RETRY 返回 0 被忽略 → 任务停在 ready、attempts 不推进
        self::assertSame(0, $this->consume($queue));

        $stat = $queue->stat($handle);
        self::assertNotNull($stat, '任务未被静默丢弃');
        self::assertSame('delayed', $stat->getState(), '按 id 重新定位后写回 delayed');
        self::assertSame(1, $stat->getReleases(), 'attempts 照常推进（否则 maxRetries 永不触发）');
        self::assertSame(1, $stat->getTimeouts(), '回收推进的 timeouts 保留');
        self::assertSame(0, $this->redis->lLen($this->readyKey('default')), 'ready 中无残留副本');
        self::assertSame(0, $this->redis->zCard($this->processingKey('default')));
        self::assertTrue($this->logger->hasWarningThatContains('lease expired during processing'));
    }

    public function testBuryAfterLeaseLostRelocatesTaskAndAdvancesBuries(): void
    {
        $queue = $this->createQueue($this->processor(function (): void {
            $this->expireLeaseAndReclaim();

            throw new \RuntimeException('boom');
        }));
        $handle = $queue->put(new FooTask('slow-fail'), new PutOptions(ttr: 60));

        self::assertSame(0, $this->consume($queue));

        $stat = $queue->stat($handle);
        self::assertNotNull($stat);
        self::assertSame('buried', $stat->getState(), '按 id 重新定位后写回 buried');
        self::assertSame(1, $stat->getBuries(), 'buries 照常推进');
        self::assertSame(1, $stat->getTimeouts());
        self::assertSame(0, $this->redis->lLen($this->readyKey('default')));
        self::assertTrue($this->logger->hasWarningThatContains('lease expired during processing'));
    }

    public function testRetryAfterLeaseLostWhenTaskAlreadyAckedElsewhereLogsError(): void
    {
        // 另一消费者回收后已消费完成（index 无此 id）：无处可补偿，至少 error 日志
        $queue = $this->createQueue($this->processor(function (string $taskId): void {
            $this->expireLeaseAndReclaim();
            $this->redis->rPop($this->readyKey('default'));
            $this->redis->hDel($this->prefix.'index', $taskId);

            throw new RetryException(60, 3);
        }));
        $queue->put(new FooTask('gone'), new PutOptions(ttr: 60));

        self::assertSame(0, $this->consume($queue), '不冒泡');

        self::assertTrue($this->logger->hasErrorThatContains('disposition discarded'), '丢弃处置必须记 error');
        self::assertSame(0, $this->redis->zCard($this->delayedKey('default')), '任务已不存在，不凭空重投');
        self::assertSame(0, $this->redis->zCard($this->buriedKey('default')));
    }

    public function testPoisonTaskStopsRerunningAfterMaxRetriesDespiteLeaseLoss(): void
    {
        // 端到端回归：处理耗时恒大于 ttr 的毒任务。修复前 attempts 永不推进
        // → 任务每次被回收后回到 ready 无限重跑；修复后按 maxRetries 收敛 buried
        $queue = $this->createQueue($this->processor(function (): void {
            $this->expireLeaseAndReclaim();

            throw new RetryException(60, 1);
        }));
        $handle = $queue->put(new FooTask('poison'), new PutOptions(ttr: 60));

        for ($i = 0; $i < 8; ++$i) {
            $this->now += 61;
            $this->consume($queue);
            $state = $queue->stat($handle)?->getState();
            if ('buried' === $state) {
                break;
            }
        }

        $stat = $queue->stat($handle);
        self::assertNotNull($stat);
        self::assertSame('buried', $stat->getState(), '重试超限后 buried，不再无限重跑');
        self::assertSame(3, $this->runs, 'maxRetries=1 时总运行次数受约束（attempts 每次推进）');
    }

    /**
     * 模拟「处理期间租约到期并被其他消费者回收」：时钟越过租约 + 触发回收.
     */
    private function expireLeaseAndReclaim(): void
    {
        $this->now += 61;
        self::assertNotNull($this->queue);
        self::assertSame(1, $this->queue->reclaimExpiredLeases(), '任务被回收回 ready');
    }

    /**
     * 单轮 consume：处理器运行到上限即停（见 {@see $runs}）.
     */
    private function consume(RedisQueue $queue, int $maxRuns = 5): int
    {
        return $queue->consume(fn (): bool => $this->runs >= $maxRuns);
    }

    private function processor(\Closure $during): ProcessorInterface
    {
        return new class($this, $during) implements ProcessorInterface {
            public function __construct(private readonly RedisQueueLeaseLostTest $test, private readonly \Closure $during)
            {
            }

            public function process(TaskInterface $task)
            {
                \assert($task instanceof FooTask);
                $this->test->countRun();
                ($this->during)((string) $task->getTaskId());

                return null;
            }
        };
    }

    public function countRun(): void
    {
        ++$this->runs;
    }

    private function createQueue(ProcessorInterface $processor, string $tube = 'default'): RedisQueue
    {
        $queue = new RedisQueue($this->redis, $this->prefix, [$tube], fn (): int => $this->now);
        $queue->setLogger($this->logger);
        $queue->registerProcessor(FooTask::class, $processor);
        $this->queue = $queue;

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
}

/**
 * 记录型 logger：断言租约丢失的 warning / error.
 */
class RecordingRedisLeaseLogger extends AbstractLogger
{
    /**
     * @var list<string>
     */
    public array $warnings = [];

    /**
     * @var list<string>
     */
    public array $errors = [];

    /**
     * @param string|\Stringable $message
     */
    public function log(mixed $level, $message, array $context = []): void
    {
        if ('warning' === $level) {
            $this->warnings[] = (string) $message;
        }
        if ('error' === $level) {
            $this->errors[] = (string) $message;
        }
    }

    public function hasWarningThatContains(string $needle): bool
    {
        foreach ($this->warnings as $warning) {
            if (str_contains($warning, $needle)) {
                return true;
            }
        }

        return false;
    }

    public function hasErrorThatContains(string $needle): bool
    {
        foreach ($this->errors as $error) {
            if (str_contains($error, $needle)) {
                return true;
            }
        }

        return false;
    }
}
