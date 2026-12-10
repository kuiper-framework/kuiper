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

use kuiper\db\Connection;
use kuiper\task\beanstalk\BeanstalkQueue;
use kuiper\task\db\DbQueue;
use kuiper\task\exception\RetryException;
use kuiper\task\fixture\DbTaskTableTrait;
use kuiper\task\fixture\FooTask;
use kuiper\task\fixture\FooTaskProcessor;
use kuiper\task\redis\RedisQueue;
use kuiper\task\support\BeanstalkConnection;
use kuiper\task\support\Wait;
use Pheanstalk\Pheanstalk;
use Pheanstalk\Values\TubeName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * 跨驱动行为一致性参数化测试（组件承诺的固化：换驱动语义不漂移）.
 *
 * 同一组场景（投递往返 / 延迟投递 / 重试 N+2 上限 / 毒任务兜底 /
 * tube 隔离）在 beanstalkd / db / redis 三真实驱动下跑**同一断言集**；
 * 各驱动独立探测可用性（连不上该驱动 skip，不阻塞其他驱动）。
 *
 * 断言对齐原则：以接口面（QueueInterface / ConsumerInterface /
 * QueueStatInterface / TaskStat 状态与计数）为准，不探测驱动内部结构；
 * 毒 payload 的现场保留因存储介质不同按各驱动终态断言（场景承诺
 * 「不崩溃、不丢任务、保留现场」一致）。
 *
 * 时钟缝：db / redis 注入可变时钟（推迟 $now 即到期）；beanstalkd 的
 * 延迟是服务端真实时钟（短 delay + sleep 验证）。
 */
class CrossDriverConsistencyTest extends TestCase
{
    use DbTaskTableTrait;

    private const DEFAULT_DB_DSN = 'mysql:dbname=kuiper_test;host=127.0.0.1;port=23306;charset=utf8mb4';

    private const DEFAULT_DB_USER = 'root';

    private const DEFAULT_DB_PASS = 'root';

    /**
     * 可变时钟：驱动名 → 当前 unix 秒（db / redis 的 clock 缝）.
     *
     * @var array<string, int>
     */
    private array $clockNow = [];

    public static function provideDrivers(): array
    {
        return [
            'beanstalkd' => ['beanstalkd'],
            'db' => ['db'],
            'redis' => ['redis'],
        ];
    }

    /**
     * 场景 1 投递往返：put → consume 处理一次 → 队列清空（再消费空转）→
     * stat 归 null（成功即删，无 done 残留）.
     */
    #[DataProvider('provideDrivers')]
    public function testPutConsumeRoundTrip(string $driver): void
    {
        $sut = $this->createDriver($driver, ['orders']);
        try {
            $handle = $sut->queue->put(new FooTask('payload-1'));

            self::assertNotSame('', $handle->getId(), 'TaskHandle 持有驱动侧任务 id');
            self::assertSame(1, $sut->queue->consume(), '单条任务一次消费处理');
            self::assertCount(1, $sut->processor->processed);
            self::assertSame('payload-1', $sut->processor->processed[0]->arg);
            self::assertSame(0, $sut->queue->consume(), '消费完成队列空转');
            self::assertNull($sut->stat($handle), '成功任务无状态残留（stat 归 null）');
        } finally {
            $sut->cleanup();
        }
    }

    /**
     * 场景 2 延迟投递：put(delay) 未到期不可消费，到期后正常消费.
     */
    #[DataProvider('provideDrivers')]
    public function testDelayedTaskNotConsumableUntilDue(string $driver): void
    {
        $sut = $this->createDriver($driver, ['orders']);
        try {
            // beanstalkd 分支 delay 取 30s：断言的是「未到期不可消费」，
            // 旧值 5s 在 CI 慢机上 put→consume 之间就可能跨过 5s 边界
            // （任务已到期被消费），断言随机器负载漂移
            $delay = 'beanstalkd' === $driver ? 30 : 5;
            $handle = $sut->queue->put(new FooTask('later'), new PutOptions(delay: $delay));

            self::assertSame(0, $sut->queue->consume(), '未到期的延迟任务不可消费');

            // 推进到期：db / redis 推注入时钟；beanstalkd 延迟是服务端
            // 真实时钟，条件轮询等任务到期（delayed → ready），不赌固定
            // sleep 的时序——delay 是 30s，轮询上限给足余量
            if ('beanstalkd' === $driver) {
                self::assertTrue(
                    Wait::until(fn (): bool => 'ready' === $sut->stat($handle)?->getState(), 40.0),
                    'delay 30s 后任务应到期回到 ready',
                );
            } else {
                $this->clockNow[$driver] += 6;
            }

            self::assertSame(1, $sut->queue->consume(), '到期后延迟任务可消费');
            self::assertCount(1, $sut->processor->processed);
        } finally {
            $sut->cleanup();
        }
    }

    /**
     * 场景 3 重试上限 N+2 口径：maxRetries=1 时任务**恰好运行 3 次**
     * （初跑 + 2 次重试），超限落毒任务终态（buried + buries=1）——
     * 四驱动统一 `计数 > maxRetries` 判定（重试 delay=0，同一消费轮
     * 内立即重投，单次 consume 跑满三次）.
     */
    #[DataProvider('provideDrivers')]
    public function testRetryUpperBoundRunsExactlyNPlusTwoTimes(string $driver): void
    {
        $sut = $this->createDriver($driver, ['orders']);
        try {
            // 始终抛 RetryException(delay=0, maxRetries=1)：delay 0 让重投
            // 立即可抢占（同一消费轮内跑满三次），不依赖时钟推进
            $flaky = new class implements ProcessorInterface {
                public int $runCount = 0;

                public function process(TaskInterface $task)
                {
                    ++$this->runCount;

                    throw new RetryException(delay: 0, maxRetries: 1);
                }
            };
            $sut->queue->registerProcessor(FooTask::class, $flaky);
            $handle = $sut->queue->put(new FooTask('flaky'));

            // 单次消费：run1（release）→ run2（release）→ run3（releases=2 > 1 → bury）
            self::assertSame(0, $sut->queue->consume(), '重试不计入处理数');
            self::assertSame(0, $sut->queue->consume(), '超限后队列空转');

            $stat = $sut->stat($handle);
            self::assertNotNull($stat);
            self::assertSame('buried', $stat->getState(), '重试超限毒任务终态 buried');
            self::assertSame(1, $stat->getBuries(), 'buries 计数 +1');

            self::assertSame(3, $flaky->runCount, 'maxRetries=1 恰好运行 3 次（N+2 口径）');
        } finally {
            $sut->cleanup();
        }
    }

    /**
     * 场景 4 毒 payload 兜底：队列介质损坏（非 serialize 数据）不崩溃、
     * 不丢任务、保留现场（终态因存储介质各异，分驱动断言）.
     */
    #[DataProvider('provideDrivers')]
    public function testPoisonPayloadPreservedWithoutCrash(string $driver): void
    {
        $sut = $this->createDriver($driver, ['orders']);
        try {
            match ($driver) {
                'beanstalkd' => (static function () use ($sut): void {
                    $sut->pheanstalk->useTube(new TubeName($sut->tubeName));
                    $sut->pheanstalk->put('not-a-serialized-task');
                })(),
                'db' => $sut->pdo->exec("INSERT INTO {$sut->table} (tube, payload, priority, state, available_at, ttr, created_at, updated_at) VALUES ('orders', 'not-a-serialized-task', 1024, 'ready', 0, 60, 0, 0)"),
                'redis' => $sut->redis->lPush($sut->prefix.'ready:orders', '999:60:0:0:0:0:0:not-a-serialized-task'),
            };

            self::assertSame(0, $sut->queue->consume(), '毒 payload 不计处理数');
            self::assertSame(0, $sut->queue->consume(), '毒任务处置后不再重复消费');

            match ($driver) {
                'beanstalkd' => self::assertNotNull($sut->pheanstalk->peekBuried(), '毒 payload bury 保留现场'),
                'db' => self::assertSame(1, (int) $sut->pdo->query("SELECT COUNT(*) FROM {$sut->table} WHERE state = 'buried'")->fetchColumn(), '毒 payload buried 行保留现场'),
                'redis' => self::assertSame(1, $sut->redis->zCard($sut->prefix.'buried:orders'), '毒 payload buried member 保留现场'),
            };
        } finally {
            $sut->cleanup();
        }
    }

    /**
     * 场景 5 tube 隔离：投递侧指定 tube 与消费侧 tube 配置互不越界——
     * 消费 tube a 看不到 tube b 的任务，反之亦然（db / redis 共享同一
     * 存储资源验证 tube 维度隔离，而非表 / 键空间隔离）.
     */
    #[DataProvider('provideDrivers')]
    public function testTubeIsolationBetweenPutAndConsume(string $driver): void
    {
        $sutA = $this->createDriver($driver, ['tube-a']);
        // db / redis 的存储分区在表 / 键空间层（createDriver 默认每实例
        // 独立），tube 隔离必须共享底层资源才有验证意义
        $sutB = 'beanstalkd' === $driver
            ? $this->createDriver($driver, ['tube-b'])
            : $this->createDriver($driver, ['tube-b'], $sutA);
        try {
            $sutA->queue->put(new FooTask('for-a'));
            // 经 queueA 投递显式 tube b 的任务（能力位允许，落到 b 的存储分区）
            $sutA->queue->put(new FooTask('for-b'), new PutOptions(tube: $sutB->tubeNameOf('tube-b')));

            self::assertSame(1, $sutA->queue->consume(), '消费 tube-a 只处理 tube-a 任务');
            self::assertCount(1, $sutA->processor->processed);
            self::assertSame('for-a', $sutA->processor->processed[0]->arg);

            self::assertSame(1, $sutB->queue->consume(), '消费 tube-b 只处理 tube-b 任务');
            self::assertCount(1, $sutB->processor->processed);
            self::assertSame('for-b', $sutB->processor->processed[0]->arg);
        } finally {
            $sutA->cleanup();
            $sutB->cleanup();
        }
    }

    /**
     * 按驱动构建队列与配套资源（每个用例独立命名，互不污染）.
     *
     * @param list<string> $tubes 消费 tube 列表（首项为投递默认）
     * @param object|null  $share 共享底层存储的既有 SUT（tube 隔离场景：
     *                            db 复用同表、redis 复用同连接键空间）
     *
     * @return object SUT 句柄：queue（QueueInterface&ConsumerInterface）/ processor /
     *                stat(TaskHandle): ?TaskStat / cleanup()（资源清理）方法与
     *                驱动底层资源（pheanstalk / pdo+table / redis+prefix）属性
     */
    private function createDriver(string $driver, array $tubes, ?object $share = null): object
    {
        $suffix = bin2hex(random_bytes(4));
        $processor = new FooTaskProcessor();

        return match ($driver) {
            'beanstalkd' => $this->createBeanstalkdDriver($suffix, $tubes[0], $processor),
            'db' => $this->createDbDriver($suffix, $tubes, $processor, $share),
            'redis' => $this->createRedisDriver($suffix, $tubes, $processor, $share),
        };
    }

    /**
     * @return object SUT 句柄（queue / processor 属性 + stat / cleanup 方法 +
     *                pheanstalk / tubeName 属性）
     */
    private function createBeanstalkdDriver(string $suffix, string $tube, FooTaskProcessor $processor): object
    {
        [$host, $port] = explode(':', (string) (getenv('TASK_BEANSTALK_TEST_DSN') ?: '127.0.0.1:11300'));
        $host = (string) $host;
        $port = (int) $port;
        $conn = @fsockopen($host, $port, $errno, $errstr, 1);
        if (false === $conn) {
            $this->markTestSkipped("beanstalkd 不可用（{$host}:{$port}）：$errstr");
        }
        fclose($conn);

        $tubeName = 'p0-xdrv-'.$suffix.'-'.$tube;
        $pheanstalk = BeanstalkConnection::connect($host, $port);
        $queue = new BeanstalkQueue($host, $port, $tubeName);
        $this->wireQueue($queue, $processor);

        return new class($queue, $processor, $pheanstalk, $tubeName) {
            public function __construct(
                public readonly QueueInterface&ConsumerInterface $queue,
                public readonly FooTaskProcessor $processor,
                public readonly Pheanstalk $pheanstalk,
                public readonly string $tubeName,
            ) {
            }

            public function stat(TaskHandle $handle): ?TaskStat
            {
                return $this->queue->stat($handle);
            }

            public function tubeNameOf(string $tube): string
            {
                // beanstalkd 测试 tube 带随机后缀（资源卫生），映射真实 tube 名
                return str_contains($tube, $this->tubeName) ? $tube : $this->tubeName;
            }

            public function cleanup(): void
            {
                try {
                    $this->pheanstalk->useTube(new TubeName($this->tubeName));
                    foreach (['peekReady', 'peekDelayed', 'peekBuried'] as $peek) {
                        while (null !== ($job = $this->pheanstalk->{$peek}())) {
                            $this->pheanstalk->delete($job);
                        }
                    }
                } catch (\Throwable) {
                    // 清理失败不影响测试结果
                }
            }
        };
    }

    /**
     * @param list<string> $tubes
     *
     * @return object SUT 句柄（queue / processor 属性 + stat / cleanup 方法 +
     *                pdo / table 属性）
     */
    private function createDbDriver(string $suffix, array $tubes, FooTaskProcessor $processor, ?object $share = null): object
    {
        $dsn = (string) (getenv('KUIPER_TEST_MYSQL_DSN') ?: self::DEFAULT_DB_DSN);
        $user = (string) (getenv('KUIPER_TEST_MYSQL_USER') ?: self::DEFAULT_DB_USER);
        $pass = (string) (getenv('KUIPER_TEST_MYSQL_PASS') ?: self::DEFAULT_DB_PASS);
        if (null !== $share) {
            // tube 隔离场景：与既有 SUT 共享同一张表（隔离只发生在 tube 列）
            $pdo = $share->pdo;
            $table = $share->table;
        } else {
            try {
                $pdo = new \PDO($dsn, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 2]);
                // SELECT 结果集需消费（PDO::exec 不消费 SELECT，同 DbQueueTest）
                $pdo->query('SELECT 1')->closeCursor();
            } catch (\PDOException $e) {
                $this->markTestSkipped("MySQL 不可用（{$dsn}）：{$e->getMessage()}");
            }
            $table = 'kuiper_task_xdrv_'.$suffix;
            $this->createTaskTable($pdo, $table);
        }

        $this->clockNow['db'] ??= 1_700_000_000;
        $queue = new DbQueue(new Connection($dsn, $user, $pass), $table, $tubes, fn (): int => $this->clockNow['db']);
        $this->wireQueue($queue, $processor);

        return new class($queue, $processor, $pdo, $table) {
            public function __construct(
                public readonly QueueInterface&ConsumerInterface $queue,
                public readonly FooTaskProcessor $processor,
                public readonly \PDO $pdo,
                public readonly string $table,
            ) {
            }

            public function stat(TaskHandle $handle): ?TaskStat
            {
                return $this->queue->stat($handle);
            }

            public function tubeNameOf(string $tube): string
            {
                return $tube; // db 的 tube 值即配置值，无前缀映射
            }

            public function cleanup(): void
            {
                $this->pdo->exec('DROP TABLE IF EXISTS '.$this->table);
            }
        };
    }

    /**
     * @param list<string> $tubes
     *
     * @return object SUT 句柄（queue / processor 属性 + stat / cleanup 方法 +
     *                redis / prefix 属性）
     */
    private function createRedisDriver(string $suffix, array $tubes, FooTaskProcessor $processor, ?object $share = null): object
    {
        if (null !== $share) {
            // tube 隔离场景：与既有 SUT 共享同一连接与键空间（隔离只发生在键前缀内的 tube 维度）
            return $this->buildRedisSut($share->redis, $share->prefix, $tubes, $processor);
        }
        $host = (string) (getenv('KUIPER_TEST_REDIS_HOST') ?: '127.0.0.1');
        $port = (int) (getenv('KUIPER_TEST_REDIS_PORT') ?: 6379);
        // 无 redis 扩展时 new \Redis() 抛 Error（非 RedisException），先显式跳过（TODO #59）
        if (!class_exists(\Redis::class)) {
            $this->markTestSkipped('需要 redis 扩展（\Redis 类不存在）');
        }
        try {
            $redis = new \Redis();
            $connected = $redis->connect($host, $port, 2.0);
            if (!$connected) {
                throw new \RedisException("cannot connect {$host}:{$port}");
            }
            $redis->ping();
        } catch (\RedisException $e) {
            $this->markTestSkipped("redis 不可用（{$host}:{$port}）：{$e->getMessage()}");
        }
        $prefix = 'kuiper-xdrv-'.$suffix.':';

        return $this->buildRedisSut($redis, $prefix, $tubes, $processor);
    }

    /**
     * @param list<string> $tubes
     *
     * @return object SUT 句柄（queue / processor 属性 + stat / cleanup 方法 +
     *                redis / prefix 属性）
     */
    private function buildRedisSut(\Redis $redis, string $prefix, array $tubes, FooTaskProcessor $processor): object
    {
        $this->clockNow['redis'] ??= 1_700_000_000;
        $queue = new RedisQueue($redis, $prefix, $tubes, fn (): int => $this->clockNow['redis']);
        $this->wireQueue($queue, $processor);

        return new class($queue, $processor, $redis, $prefix) {
            public function __construct(
                public readonly QueueInterface&ConsumerInterface $queue,
                public readonly FooTaskProcessor $processor,
                public readonly \Redis $redis,
                public readonly string $prefix,
            ) {
            }

            public function stat(TaskHandle $handle): ?TaskStat
            {
                return $this->queue->stat($handle);
            }

            public function tubeNameOf(string $tube): string
            {
                return $tube; // redis 的 tube 值即配置值（键前缀内分队列）
            }

            public function cleanup(): void
            {
                try {
                    $iterator = null;
                    while (false !== ($keys = $this->redis->scan($iterator, $this->prefix.'*', 100))) {
                        if ([] !== $keys) {
                            $this->redis->del(...$keys);
                        }
                    }
                    $this->redis->close();
                } catch (\RedisException) {
                    // 清理失败不影响测试结果
                }
            }
        };
    }

    /**
     * 队列公共接线：处理器注册（FooTask → 共享 FooTaskProcessor）+
     * 直调容器（无事件总线，生命周期事件跳过——事件派发一致性由
     * TaskLifecycleEventTest / DbQueueTest / RedisQueueTest 覆盖）.
     */
    private function wireQueue(AbstractQueue $queue, FooTaskProcessor $processor): void
    {
        $queue->setContainer(new class($processor) implements ContainerInterface {
            public function __construct(private readonly FooTaskProcessor $processor)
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
        });
        $queue->setLogger(new NullLogger());
        $queue->registerProcessor(FooTask::class, $processor);
    }
}
