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
use kuiper\task\db\DbQueue;
use kuiper\task\event\TaskFailedEvent;
use kuiper\task\event\TaskProcessedEvent;
use kuiper\task\exception\RetryException;
use kuiper\task\exception\TaskProcessorNotFoundException;
use kuiper\task\exception\UnsupportedCapabilityException;
use kuiper\task\fixture\DbTaskTableTrait;
use kuiper\task\fixture\FooTask;
use kuiper\task\fixture\FooTaskProcessor;
use kuiper\task\fixture\MarkedTask;
use kuiper\task\fixture\OrphanTask;
use kuiper\task\fixture\RecordingEventDispatcher;
use kuiper\task\support\Wait;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\NullLogger;

/**
 * db 驱动集成测试：跑真实 MySQL 8（127.0.0.1:23306 kuiper_test，可用
 * env KUIPER_TEST_MYSQL_DSN / _USER / _PASS 覆盖；连不上整类 skip，
 * 对照 db 包集成测试与 BeanstalkQueueTest 的可用性探测方式）.
 *
 * 每个用例使用独立随机表名，互不污染；SKIP LOCKED 并发语义用双连接
 * 持锁验证 + pcntl_fork 双进程并发消费验证.
 */
class DbQueueTest extends TestCase
{
    use DbTaskTableTrait;

    /**
     * 与 tests/integration/db 相同的默认连接参数（docker compose 端口）.
     */
    private const DEFAULT_DSN = 'mysql:dbname=kuiper_test;host=127.0.0.1;port=23306;charset=utf8mb4';

    private const DEFAULT_USER = 'root';

    private const DEFAULT_PASS = 'root';

    private string $table;

    /**
     * 可变时钟：当前 unix 秒（测试注入 {@see DbQueue} 的 clock 缝）.
     */
    private int $now;

    private \PDO $pdo;

    private Connection $connection;

    private FooTaskProcessor $processor;

    private DbQueue $queue;

    protected function setUp(): void
    {
        foreach (['skip-locked', 'two-workers'] as $suffix) {
            @unlink($this->resultsFile($suffix));
            @unlink($this->errorFile($suffix));
        }
        $dsn = (string) (getenv('KUIPER_TEST_MYSQL_DSN') ?: self::DEFAULT_DSN);
        $user = (string) (getenv('KUIPER_TEST_MYSQL_USER') ?: self::DEFAULT_USER);
        $pass = (string) (getenv('KUIPER_TEST_MYSQL_PASS') ?: self::DEFAULT_PASS);
        try {
            $probe = new \PDO($dsn, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 2]);
            // 不能用 exec('SELECT 1')：PDO::exec 不消费 SELECT 结果集，
            // 同一连接的下一条语句会报 2014（unbuffered queries active）
            $probe->query('SELECT 1')->closeCursor();
        } catch (\PDOException $e) {
            $this->markTestSkipped("MySQL 不可用（{$dsn}）：{$e->getMessage()}");
        }

        $this->table = 'kuiper_task_test_'.bin2hex(random_bytes(4));
        $this->now = 1700000000;
        $this->createTaskTable($probe, $this->table);
        $this->pdo = $probe;
        $this->connection = $this->createConnection();
        $this->processor = new FooTaskProcessor();
        $this->queue = $this->createQueue($this->processor);
    }

    protected function tearDown(): void
    {
        if (!isset($this->pdo)) {
            return;
        }
        $this->pdo->exec('DROP TABLE IF EXISTS '.$this->table);
    }

    public function testPutAndConsumeRoundTrip(): void
    {
        $handle = $this->queue->put(new FooTask('hello'));

        self::assertNotSame('', $handle->getId(), 'TaskHandle 持有自增 id');
        $processed = $this->queue->consume();
        self::assertSame(1, $processed);
        self::assertCount(1, $this->processor->processed);
        self::assertSame('hello', $this->processor->processed[0]->arg);
        // 成功任务已 DELETE：表无残留、再次 consume 空转返回 0
        self::assertSame(0, $this->rowCount(null), '处理成功的任务从表中删除（无 done 状态残留）');
        self::assertSame(0, $this->queue->consume());
    }

    public function testPutPayloadIsSerializedTaskDto(): void
    {
        $this->queue->put(new FooTask('dto'));

        $row = $this->fetchReadyRow();
        self::assertNotNull($row);
        $task = unserialize((string) $row['payload'], ['allowed_classes' => true]);
        self::assertInstanceOf(FooTask::class, $task, 'payload 列是 serialize 强类型任务 DTO（与 file/beanstalkd 同源）');
        self::assertSame('dto', $task->arg);
    }

    public function testDelayedTaskNotConsumableUntilAvailableAt(): void
    {
        $handle = $this->queue->put(new FooTask('later'), new PutOptions(delay: 5));

        $stat = $this->queue->stat($handle);
        self::assertNotNull($stat);
        self::assertSame('delayed', $stat->getState(), 'available_at 未到期映射 delayed 状态');
        self::assertSame(0, $this->queue->consume(), 'available_at 未到期不可抢占');
        self::assertCount(0, $this->processor->processed);

        $this->now += 5;
        $stat = $this->queue->stat($handle);
        self::assertNotNull($stat);
        self::assertSame('ready', $stat->getState(), '到期后回到 ready');
        self::assertSame(1, $this->queue->consume());
        self::assertSame(['later'], array_map(static fn (FooTask $t) => $t->arg, $this->processor->processed));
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
            'priority 能力：同 tube 内低数值优先（ORDER BY priority, id）'
        );
    }

    public function testRetryExceptionRequeuesThenBuriedWhenExhausted(): void
    {
        $this->queue->registerProcessor(FooTask::class, new class implements ProcessorInterface {
            public function process(TaskInterface $task)
            {
                throw new RetryException(delay: 3, maxRetries: 1);
            }
        });
        $handle = $this->queue->put(new FooTask('flaky'));

        // 第 1 次消费：attempts=0 <= maxRetries → 写回 ready 退避重投
        self::assertSame(0, $this->queue->consume(), '重试不计入处理数');
        $stat = $this->queue->stat($handle);
        self::assertNotNull($stat);
        self::assertSame(1, $stat->getReleases(), 'RetryException 计入 attempts（stat.releases）');
        self::assertSame('delayed', $stat->getState(), '退避窗口内不可抢占（available_at = now + delay）');

        // 退避窗口过后第 2 次消费：attempts=1 > maxRetries? 否 → 继续写回 ready
        // （attempts > maxRetries 才 buried：maxRetries=N 总运行 N+2 次，对齐 job-queue 现网语义）
        $this->now += 3;
        self::assertSame(0, $this->queue->consume());
        $stat = $this->queue->stat($handle);
        self::assertNotNull($stat);
        self::assertSame(2, $stat->getReleases(), '未超限继续写回 ready');

        $this->now += 3;
        // 第 3 次消费：attempts=2 > maxRetries=1 → buried（毒任务兜底）
        self::assertSame(0, $this->queue->consume());
        $stat = $this->queue->stat($handle);
        self::assertNotNull($stat);
        self::assertSame('buried', $stat->getState(), '重试超限 buried（对照 beanstalkd bury）');
        self::assertSame(1, $stat->getBuries());
        self::assertSame(2, $stat->getReleases(), 'attempts 保留不清零');
    }

    public function testRetryZeroMaxRetriesStillRunsTwice(): void
    {
        $this->queue->registerProcessor(FooTask::class, new class implements ProcessorInterface {
            public function process(TaskInterface $task)
            {
                throw new RetryException(delay: 0, maxRetries: 0);
            }
        });
        $handle = $this->queue->put(new FooTask('flaky'));

        // 第 1 次消费：attempts=0 > maxRetries=0? 否 → 仍写回重投（N=0 总运行 N+2=2 次）
        self::assertSame(0, $this->queue->consume(), 'maxRetries=0 首次失败仍重投一次');
        $stat = $this->queue->stat($handle);
        self::assertNotNull($stat);
        self::assertSame(1, $stat->getReleases());

        // 第 2 次消费：attempts=1 > 0 → buried
        self::assertSame(0, $this->queue->consume());
        $stat = $this->queue->stat($handle);
        self::assertNotNull($stat);
        self::assertSame('buried', $stat->getState(), 'attempts > maxRetries=0 后停止重试');
        self::assertSame(1, $stat->getBuries());
    }

    public function testRetryKeepsOriginalPriority(): void
    {
        $this->queue->registerProcessor(FooTask::class, new class implements ProcessorInterface {
            public function process(TaskInterface $task)
            {
                throw new RetryException(delay: 0, maxRetries: 3);
            }
        });
        $handle = $this->queue->put(new FooTask('prioritized'), new PutOptions(priority: 7));

        $this->queue->consume();
        $stat = $this->queue->stat($handle);
        self::assertNotNull($stat);
        self::assertSame(7, $stat->getPriority(), '重试保持原优先级（对照 beanstalkd release 原优先级）');
    }

    public function testUnhandledExceptionBuriesTask(): void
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
        self::assertSame('buried', $stat->getState(), '毒任务兜底：普通异常 buried 保留现场');
        self::assertSame(1, $stat->getBuries());
    }

    public function testLifecycleEventsDispatchedAtDisposalPoints(): void
    {
        // 四个处置点（成功 / RetryException 退避重投 / 重试超限 bury /
        // 普通异常 bury）都派发生命周期事件，与 file / beanstalkd 驱动
        // 统一（对照 TaskLifecycleEventTest 同组断言）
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

        // ① 成功：TaskProcessedEvent（DELETE 落地后）
        $queue->put(new FooTask('ok'));
        self::assertSame(1, $queue->consume());
        /** @var list<TaskProcessedEvent> $processed */
        $processed = $dispatcher->eventsOfType(TaskProcessedEvent::class);
        self::assertCount(1, $processed);
        self::assertSame('db', $processed[0]->driver);
        self::assertInstanceOf(FooTask::class, $processed[0]->task);
        self::assertNotSame('', $processed[0]->taskId, 'taskId 是队列侧行 id');

        // ② RetryException 未超限（maxRetries=0、attempts=0）：DISPOSITION_RETRY
        $queue->put(new MarkedTask(2));
        $failing->retryable = true;
        self::assertSame(0, $queue->consume());
        // ③ 下一轮 attempts=1 > maxRetries=0：DISPOSITION_BURIED
        self::assertSame(0, $queue->consume());

        // ④ 普通异常：DISPOSITION_BURIED
        $queue->put(new MarkedTask(3));
        $failing->retryable = false;
        self::assertSame(0, $queue->consume());

        /** @var list<TaskFailedEvent> $failed */
        $failed = $dispatcher->eventsOfType(TaskFailedEvent::class);
        self::assertCount(3, $failed, '四个处置点派发三次失败事件');
        self::assertSame(TaskFailedEvent::DISPOSITION_RETRY, $failed[0]->disposition);
        self::assertSame(TaskFailedEvent::DISPOSITION_BURIED, $failed[1]->disposition);
        self::assertSame(TaskFailedEvent::DISPOSITION_BURIED, $failed[2]->disposition);
        self::assertSame('boom', $failed[2]->throwable->getMessage());
        self::assertSame('db', $failed[0]->driver);
    }

    public function testCorruptedPayloadBuriesTask(): void
    {
        // 直接插非 serialize 数据（毒 payload），payload 原样保留可排查
        $this->pdo->prepare('INSERT INTO '.$this->table." (tube, payload, priority, state, available_at, ttr, created_at, updated_at) VALUES ('default', ?, 1024, 'ready', 0, 60, 0, 0)")
            ->execute(['not-a-serialized-task']);

        self::assertSame(0, $this->queue->consume());
        $row = $this->pdo->query('SELECT state, payload FROM '.$this->table)->fetch(\PDO::FETCH_ASSOC);
        self::assertNotFalse($row);
        self::assertSame('buried', $row['state'], '毒 payload buried 保留现场');
        self::assertSame('not-a-serialized-task', $row['payload']);
    }

    public function testStatMapsRowFields(): void
    {
        $handle = $this->queue->put(new FooTask('tracked'), new PutOptions(priority: 512, ttr: 120));

        $stat = $this->queue->stat($handle);
        self::assertNotNull($stat);
        self::assertSame($handle->getId(), $stat->getId());
        self::assertSame('default', $stat->getTube());
        self::assertSame('ready', $stat->getState());
        self::assertSame(512, $stat->getPriority(), 'PutOptions.priority 透传');
        self::assertSame(120, $stat->getTtr(), 'PutOptions.ttr 透传');
        self::assertSame(0, $stat->getReleases());
        self::assertSame(0, $stat->getReserves());
        self::assertSame(0, $stat->getTimeouts());
        self::assertSame(0, $stat->getBuries());
        self::assertSame(0, $stat->getKicks());

        // 消费完成后行被删除：stat 返回 null
        $this->queue->consume();
        self::assertNull($this->queue->stat($handle), '已删除任务 stat 为 null');
    }

    public function testStatCountsReservesAcrossConsumptions(): void
    {
        $this->queue->registerProcessor(FooTask::class, new class implements ProcessorInterface {
            public function process(TaskInterface $task)
            {
                throw new RetryException(delay: 5, maxRetries: 2);
            }
        });
        $handle = $this->queue->put(new FooTask('counted'));

        $this->queue->consume();
        $this->now += 5;
        $this->queue->consume();
        $stat = $this->queue->stat($handle);
        self::assertNotNull($stat);
        self::assertSame(2, $stat->getReserves(), 'reserves 累计抢占次数');
        self::assertSame(2, $stat->getReleases(), 'releases 映射 attempts（两次 RetryException 各 +1）');
    }

    public function testTubeIsolation(): void
    {
        // 往未配置的 tube 投递：本驱动只消费配置的 tubes，不越界
        $this->queue->put(new FooTask('other-tube'), new PutOptions(tube: 'sms'));
        self::assertSame(0, $this->queue->consume(), 'tube 隔离：不消费配置外 tube 的任务');
        self::assertCount(0, $this->processor->processed);

        // PutOptions::tube 的 'default' 占位映射配置默认 tube，正常消费
        $this->queue->put(new FooTask('my-tube'));
        self::assertSame(1, $this->queue->consume());
        self::assertSame(['my-tube'], array_map(static fn (FooTask $t) => $t->arg, $this->processor->processed));
    }

    public function testMultipleTubesConsumed(): void
    {
        $queue = $this->createQueue($this->processor, ['default', 'sms']);
        $queue->put(new FooTask('from-sms'), new PutOptions(tube: 'sms'));
        $queue->put(new FooTask('from-default'));

        self::assertSame(2, $queue->consume(), '配置多个 tube 时全部消费');
        self::assertCount(2, $this->processor->processed);
    }

    public function testCapabilitiesDeclareFullSemanticsWithoutOnFinish(): void
    {
        $caps = $this->queue->capabilities();

        self::assertTrue($caps->delay);
        self::assertTrue($caps->priority);
        self::assertTrue($caps->tube);
        self::assertTrue($caps->ttr);
        self::assertTrue($caps->stat);
        self::assertFalse($caps->onFinish, 'db 驱动无结果回传通道');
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

    public function testLeaseReclaimRollsBackExpiredReserved(): void
    {
        $handle = $this->queue->put(new FooTask('abandoned'));
        $this->queue->consume();
        self::assertCount(1, $this->processor->processed, '前置：任务被正常消费');
        $this->processor->processed = [];
        $this->queue->put(new FooTask('second'));
        // 模拟消费者崩溃：抢占后停留在 reserved（事务提交、任务不处理）
        $reservedId = $this->reserveOnly();
        self::assertNotSame('', $reservedId);

        // 未过 ttr（60s）：租约有效，不回收
        $this->now += 30;
        self::assertSame(0, $this->queue->reclaimExpiredLeases(), '未到期租约不回收');
        $stat = $this->queue->stat(new TaskHandle($reservedId));
        self::assertNotNull($stat);
        self::assertSame('reserved', $stat->getState());

        // 超过 ttr：回滚 ready、计数 timeouts，可再次被抢占
        $this->now += 31;
        self::assertSame(1, $this->queue->reclaimExpiredLeases());
        $stat = $this->queue->stat(new TaskHandle($reservedId));
        self::assertNotNull($stat);
        self::assertSame('ready', $stat->getState(), 'ttr 到期回滚 ready');
        self::assertSame(1, $stat->getTimeouts(), '租约回收计入 timeouts');
        self::assertSame(1, $stat->getReserves(), '历史抢占计数保留');

        self::assertSame(1, $this->queue->consume());
        self::assertSame(['second'], array_map(static fn (FooTask $t) => $t->arg, $this->processor->processed));
        self::assertNull($this->queue->stat($handle), '首轮消费的任务不受回收影响（已删除）');
    }

    public function testConcurrentReserveSkipsLockedRows(): void
    {
        // 双连接模拟两个消费进程：A 持锁未提交（SQL 形状与产品 reserve()
        // 完全一致——含 tube IN 条件保证走 idx_task_poll 单行锁；无 tube
        // 条件的 SELECT FOR UPDATE 会被 optimizer 引到 idx_task_reclaim
        // 全区间加锁，失去模拟意义），B 的 consume 必须跳过被锁行拿到
        // 第二行（SKIP LOCKED 生效）.
        $this->queue->put(new FooTask('task-1'), new PutOptions(priority: 100));
        $this->queue->put(new FooTask('task-2'), new PutOptions(priority: 200));

        $connectionA = $this->createConnection();
        $pdoA = $connectionA->getPdo();
        $pdoA->beginTransaction();
        try {
            $stmt = $pdoA->prepare('SELECT id, tube, payload, priority, ttr, attempts FROM '.$this->table
                .' WHERE state = ? AND available_at <= ? AND tube IN (?) ORDER BY priority, id LIMIT 1 FOR UPDATE');
            $stmt->execute(['ready', $this->now, 'default']);
            $rowA = $stmt->fetch(\PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            self::assertIsArray($rowA, 'A 锁住第一条 ready 任务（事务未提交）');

            $queueB = $this->createQueue(new class($this->resultsFile('skip-locked')) implements ProcessorInterface {
                public function __construct(private readonly string $file)
                {
                }

                public function process(TaskInterface $task)
                {
                    \assert($task instanceof FooTask);
                    file_put_contents($this->file, $task->arg."\n", FILE_APPEND | LOCK_EX);

                    return null;
                }
            }, ['default'], $this->createConnection());
            $queueB->consume();
        } finally {
            // 必须释放 A 的事务：否则 tearDown 的 DROP TABLE 死等元数据锁
            $pdoA->rollBack();
        }

        $results = file($this->resultsFile('skip-locked'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        self::assertNotContains('task-1', $results, 'B 抢不到 A 锁住的行（SKIP LOCKED）');
        self::assertSame(['task-2'], $results, 'B 跳过被锁行抢占下一条');
        // A 回滚后 task-1 恢复 ready，仍在表中可被消费
        self::assertSame(1, $this->rowCount('ready'), 'A 回滚后 task-1 保留 ready 状态');
    }

    /**
     * 双进程并发消费：pcntl_fork 两个子进程各自独立连接并发抢占
     * 10 条任务，验证无重复无遗漏（SKIP LOCKED 多实例消费安全）.
     */
    public function testTwoWorkersConsumeWithoutDuplication(): void
    {
        if (!\function_exists('pcntl_fork')) {
            $this->markTestSkipped('ext-pcntl 不可用：跳过双进程并发抢占验证');
        }
        for ($i = 0; $i < 10; ++$i) {
            $this->queue->put(new FooTask('job-'.$i));
        }
        $resultsFile = $this->resultsFile('two-workers');
        $errorFile = $this->errorFile('two-workers');
        // setUp 已清理，这里再兜底一次：上一轮残留不得污染本轮
        @unlink($errorFile);

        $children = [];
        for ($w = 0; $w < 2; ++$w) {
            $pid = pcntl_fork();
            if (-1 === $pid) {
                $this->markTestSkipped('pcntl_fork 失败：跳过双进程并发抢占验证');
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
                    $queue = $this->createQueue($processor, ['default'], $this->createConnection());
                    $queue->consume();
                    // SIGKILL 退出：普通 exit 会析构继承自父进程的共享 PDO
                    // socket（发 QUIT 包），破坏父进程的连接（2006 gone away）
                    posix_kill(getmypid(), SIGKILL);
                } catch (\Throwable $e) {
                    // 异常留痕：类名 + 消息 + 文件行号写进 error 文件，
                    // 父进程读进断言信息（否则只有 exit(1)，无从定位）
                    @file_put_contents($errorFile, sprintf(
                        "[pid %d] %s: %s at %s:%d\n%s\n",
                        getmypid(),
                        $e::class,
                        $e->getMessage(),
                        $e->getFile(),
                        $e->getLine(),
                        $e->getTraceAsString()
                    ), FILE_APPEND | LOCK_EX);
                    exit(1);
                }
            }
            $children[] = $pid;
        }

        try {
            foreach ($children as $pid) {
                // 有界等待：pcntl_waitpid() 默认阻塞，子进程卡住时就是无限
                // 等待（CI 慢机上子进程与 phpunit 抢同一对核时可能迟迟不完成）
                [$exited, $status] = Wait::childExit($pid, 15.0);
                // SIGKILL 退出（wifsignaled）即消费成功；exit(1) 为消费异常
                $ok = $exited && (pcntl_wifsignaled($status) ? SIGKILL === pcntl_wtermsig($status)
                    : (pcntl_wifexited($status) && 0 === pcntl_wexitstatus($status)));
                self::assertTrue($ok, '子进程消费正常退出'.$this->childErrorDetail($errorFile));
            }

            $results = file($resultsFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            sort($results);
            $expected = [];
            for ($i = 0; $i < 10; ++$i) {
                $expected[] = 'job-'.$i;
            }
            self::assertSame($expected, $results, '双进程并发抢占：每条任务恰好处理一次（无重复无遗漏）'.$this->childErrorDetail($errorFile));
        } finally {
            // 内容已带进断言信息，用完即清，重复运行互不污染
            @unlink($errorFile);
        }
    }

    public function testPurgeBuriedDeletesOnlyExpiredRows(): void
    {
        $this->queue->put(new FooTask('old-buried'));
        // 最早投的行标记 buried 且 8 天未更新（超出保留窗口）；
        // UPDATE ... ORDER BY id DESC LIMIT 1 精确锁定最新一行
        $this->pdo->exec('UPDATE '.$this->table." SET state = 'buried', updated_at = ".($this->now - 8 * 86400).' ORDER BY id DESC LIMIT 1');
        $this->queue->put(new FooTask('fresh-buried'));
        // 最新投的行标记 buried 且 1 天未更新（保留期内）
        $this->pdo->exec('UPDATE '.$this->table." SET state = 'buried', updated_at = ".($this->now - 86400).' ORDER BY id DESC LIMIT 1');

        self::assertSame(1, $this->queue->countBuried(7), 'dry-run 计数只含过保留期的行');
        self::assertSame(1, $this->queue->purgeBuried(7));
        self::assertSame(0, $this->queue->countBuried(7));

        $remaining = $this->pdo->query('SELECT tube FROM '.$this->table." WHERE state = 'buried'")->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame(['default'], $remaining, '保留期内（1 天前）的 buried 不被删除');
    }

    public function testKickMovesBuriedBackToReady(): void
    {
        $this->queue->registerProcessor(FooTask::class, new class implements ProcessorInterface {
            public function process(TaskInterface $task)
            {
                throw new \RuntimeException('poison');
            }
        });
        $handle = $this->queue->put(new FooTask('kicked'));
        $this->queue->consume();
        $stat = $this->queue->stat($handle);
        self::assertNotNull($stat);
        self::assertSame('buried', $stat->getState());

        self::assertTrue($this->queue->kick($handle), 'kick 把 buried 任务踢回 ready');
        $stat = $this->queue->stat($handle);
        self::assertNotNull($stat);
        self::assertSame('ready', $stat->getState());
        self::assertSame(1, $stat->getKicks(), 'kick 计数保留');
        // kick 后任务重新参与抢占：毒处理器再次失败 → 第二次 buried
        self::assertSame(0, $this->queue->consume());
        $stat = $this->queue->stat($handle);
        self::assertNotNull($stat);
        self::assertSame(2, $stat->getReserves(), 'kick 后重新被抢占（reserves +1）');
        self::assertSame(2, $stat->getBuries(), '毒处理器再次失败，二次 buried');
        self::assertFalse($this->queue->kick(new TaskHandle('99999999')), '不存在或非 buried 状态的任务 kick 返回 false');
    }

    /* ------------------------------------------------------------
     * 空闲断连恢复（服务端 wait_timeout / KILL CONNECTION 后可自愈）
     * ---------------------------------------------------------- */

    public function testPutRecoversAfterServerKillsConnection(): void
    {
        $handle = $this->queue->put(new FooTask('before'));
        self::assertNotSame('', $handle->getId());

        // 服务端断连（KILL CONNECTION 等价 wait_timeout 到期的硬断，复现
        // 时抛 PDOException 2006 MySQL server has gone away）
        $clientId = (int) $this->connection->getPdo()->query('SELECT CONNECTION_ID()')->fetchColumn();
        $this->pdo->exec("KILL CONNECTION {$clientId}");

        $handle2 = $this->queue->put(new FooTask('after-kill'));
        self::assertNotSame('', $handle2->getId(), '断连后 put 重建连接并成功，而非永久失败');
    }

    public function testPutRecoversAfterWaitTimeoutElegantClose(): void
    {
        // 生产现场：wait_timeout 到期服务端优雅关闭，mysqlnd 读到 FIN 后
        // 的乱序包告警「Packets out of order」被应用全局 error handler
        // 升级成 ErrorException（非 PDOException）——断连判定必须覆盖
        set_error_handler(static function (int $severity, string $message, string $file = '', int $line = 0): bool {
            if (0 === (error_reporting() & $severity)) {
                return false;
            }

            throw new \ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            $handle = $this->queue->put(new FooTask('before'));
            self::assertNotSame('', $handle->getId());

            // 本会话 wait_timeout 降到 3 秒，空闲 3 秒后服务端优雅关闭
            $this->connection->getPdo()->exec('SET SESSION wait_timeout = 3');
            sleep(4);

            $handle2 = $this->queue->put(new FooTask('after-timeout'));
            self::assertNotSame('', $handle2->getId(), '优雅关闭（ErrorException 现场）后 put 重建连接并成功');
        } finally {
            restore_error_handler();
        }
    }

    public function testRebuiltConnectionIsReusedBySubsequentOperations(): void
    {
        $this->queue->put(new FooTask('first'));

        $clientId = (int) $this->connection->getPdo()->query('SELECT CONNECTION_ID()')->fetchColumn();
        $this->pdo->exec("KILL CONNECTION {$clientId}");

        // 断连恢复的第一步：租约回收（UPDATE 路径）在重建后的连接上执行
        self::assertSame(0, $this->queue->reclaimExpiredLeases());
        // 二次 put 复用重建后的连接
        $handle = $this->queue->put(new FooTask('second'));
        self::assertNotSame('', $handle->getId());
        // stat（SELECT 路径）读取的也是重建后的连接
        $stat = $this->queue->stat($handle);
        self::assertNotNull($stat);
        self::assertSame($handle->getId(), $stat->getId());
    }

    /* ------------------------------------------------------------
     * 工具方法
     * ---------------------------------------------------------- */

    private function createConnection(): Connection
    {
        return new Connection(
            (string) (getenv('KUIPER_TEST_MYSQL_DSN') ?: self::DEFAULT_DSN),
            (string) (getenv('KUIPER_TEST_MYSQL_USER') ?: self::DEFAULT_USER),
            (string) (getenv('KUIPER_TEST_MYSQL_PASS') ?: self::DEFAULT_PASS)
        );
    }

    private function createQueue(?ProcessorInterface $processor, array $tubes = ['default'], ?Connection $connection = null): DbQueue
    {
        $queue = new DbQueue($connection ?? $this->connection, $this->table, $tubes, fn (): int => $this->now);
        $queue->setContainer($this->createContainer($processor));
        $queue->setLogger(new NullLogger());
        if (null !== $processor) {
            $queue->registerProcessor(FooTask::class, $processor);
        }

        return $queue;
    }

    /**
     * 生命周期事件测试用队列：容器把事件总线指到 $dispatcher
     * （TaskEvent 经总线转发回队列分发，模拟 TaskEventListener 桥接）.
     */
    private function createQueueWithBus(RecordingEventDispatcher $dispatcher, ProcessorInterface $markedProcessor): DbQueue
    {
        $queue = new DbQueue($this->connection, $this->table, ['default'], fn (): int => $this->now);
        $queue->setContainer(new class($dispatcher, $markedProcessor) implements ContainerInterface {
            public function __construct(
                private readonly RecordingEventDispatcher $dispatcher,
                private readonly ProcessorInterface $markedProcessor,
            ) {
            }

            public function get(string $id): mixed
            {
                return match ($id) {
                    EventDispatcherInterface::class => $this->dispatcher,
                    default => $this->markedProcessor,
                };
            }

            public function has(string $id): bool
            {
                return true;
            }
        });
        $queue->setLogger(new NullLogger());
        $queue->registerProcessor(FooTask::class, new FooTaskProcessor());
        $queue->registerProcessor(MarkedTask::class, $markedProcessor);

        return $queue;
    }

    private function createContainer(?ProcessorInterface $processor): ContainerInterface
    {
        return new class($processor) implements ContainerInterface {
            public function __construct(private readonly ?ProcessorInterface $processor)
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

    private function reserveOnly(): string
    {
        // 反射调用 reserve()：模拟「抢占后进程崩溃、停在 reserved」的现场
        $method = new \ReflectionMethod(DbQueue::class, 'reserve');
        $row = $method->invoke($this->queue);

        return null === $row ? '' : (string) $row['id'];
    }

    private function fetchReadyRow(): ?array
    {
        $row = $this->pdo->query('SELECT id, payload FROM '.$this->table.' LIMIT 1')->fetch(\PDO::FETCH_ASSOC);

        return false === $row ? null : $row;
    }

    private function rowCount(?string $state): int
    {
        $sql = 'SELECT COUNT(*) FROM '.$this->table;
        if (null !== $state) {
            $sql .= ' WHERE state = '.$this->pdo->quote($state);
        }

        return (int) $this->pdo->query($sql)->fetchColumn();
    }

    private function resultsFile(string $suffix): string
    {
        // 同一 suffix 固定路径：写入端与读取端取到同一文件
        return sys_get_temp_dir().'/kuiper-task-db-test-'.$suffix.'.txt';
    }

    /**
     * 子进程未捕获异常的留痕文件（与 resultsFile 同机制）.
     */
    private function errorFile(string $suffix): string
    {
        return $this->resultsFile($suffix).'.error';
    }

    /**
     * 子进程异常详情：拼进断言信息（无异常时为空串）.
     */
    private function childErrorDetail(string $errorFile): string
    {
        if (!\file_exists($errorFile)) {
            return '';
        }

        return "\n子进程异常：\n".(string) file_get_contents($errorFile);
    }
}
