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
use kuiper\otel\Telemetry;
use kuiper\task\beanstalk\BeanstalkQueue;
use kuiper\task\db\DbQueue;
use kuiper\task\file\FileQueue;
use kuiper\task\fixture\DbTaskTableTrait;
use kuiper\task\fixture\FooTask;
use kuiper\task\fixture\FooTaskProcessor;
use kuiper\task\redis\RedisQueue;
use kuiper\task\support\BeanstalkConnection;
use kuiper\task\telemetry\TaskTelemetry;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Pheanstalk\Values\TubeName;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * traceparent 跨进程链路测试：put 端注入 AbstractTask traceContext 槽位
 * （serialize 自然携带）→ 消费端提取接续同一 trace（publish 与 process
 * span 同 traceId）。file 驱动全程本地；beanstalkd / db / redis 驱动需
 * 真实服务（不可用各自 skip）.
 */
class TaskTracePropagationTest extends TestCase
{
    use DbTaskTableTrait;

    private const DEFAULT_DB_DSN = 'mysql:dbname=kuiper_test;host=127.0.0.1;port=23306;charset=utf8mb4';

    private const DEFAULT_DB_USER = 'root';

    private const DEFAULT_DB_PASS = 'root';

    private InMemoryExporter $exporter;

    private string $queuePath;

    protected function setUp(): void
    {
        $this->exporter = new InMemoryExporter();
        $this->queuePath = sys_get_temp_dir().'/kuiper-trace-prop-test-'.getmypid().'/'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        Telemetry::setInstance(null);
        if (\is_dir(\dirname($this->queuePath))) {
            foreach (glob(\dirname($this->queuePath).'/*') ?: [] as $file) {
                @unlink((string) $file);
            }
            @rmdir(\dirname($this->queuePath));
        }
    }

    public function testFileQueueInjectsTraceparentAndConsumerContinuesTrace(): void
    {
        $this->enableTracing();
        $queue = new FileQueue($this->queuePath, null, new TaskTelemetry());
        $this->registerProcessor($queue, new FooTaskProcessor());

        $queue->put(new FooTask('traced'));

        // 消费前：队列行里的任务对象已携带 traceparent（serialize 信封）
        $line = trim((string) file_get_contents($this->queuePath.'/queue.txt'));
        $stored = unserialize((string) base64_decode($line, true), ['allowed_classes' => true]);
        self::assertInstanceOf(StoredTask::class, $stored);
        $traceContext = $stored->task instanceof AbstractTask ? $stored->task->getTraceContext() : null;
        self::assertNotNull($traceContext, 'put 时 traceparent 注入 AbstractTask 槽位');

        self::assertSame(1, $queue->consume());

        $spans = $this->exporter->getSpans();
        self::assertCount(2, $spans, 'publish + process 各一个 span');
        self::assertSame($spans[0]->getTraceId(), $spans[1]->getTraceId(), '消费端接续投递端同一条 trace');
    }

    public function testFileQueueWithoutTelemetryLeavesTraceContextNull(): void
    {
        Telemetry::setInstance(null);
        $queue = new FileQueue($this->queuePath, null, null);
        $this->registerProcessor($queue, new FooTaskProcessor());

        $queue->put(new FooTask('no-telemetry'));

        $line = trim((string) file_get_contents($this->queuePath.'/queue.txt'));
        $stored = unserialize((string) base64_decode($line, true), ['allowed_classes' => true]);
        self::assertInstanceOf(StoredTask::class, $stored);
        self::assertNull($stored->task->getTraceContext(), '未装配埋点时槽位保持 null');
        self::assertSame(1, $queue->consume());
    }

    public function testBeanstalkQueueInjectsTraceparentAndConsumerContinuesTrace(): void
    {
        $conn = @fsockopen('127.0.0.1', 11300, $errno, $errstr, 1);
        if (false === $conn) {
            $this->markTestSkipped('beanstalkd 不可用：'.(string) $errstr);
        }
        fclose($conn);

        $tube = 'p0-trace-'.bin2hex(random_bytes(4));
        $this->enableTracing();
        $queue = BeanstalkQueue::create([['host' => '127.0.0.1', 'port' => 11300]], $tube, 5, null, new TaskTelemetry());
        $this->registerProcessor($queue, new FooTaskProcessor());

        $queue->put(new FooTask('traced'));

        // 消费前：beanstalkd payload 里任务对象的 traceContext 非空
        $pheanstalk = BeanstalkConnection::connect('127.0.0.1', 11300);
        $pheanstalk->useTube(new TubeName($tube));
        $job = $pheanstalk->peekReady();
        self::assertNotNull($job);
        $payloadTask = unserialize($job->getData(), ['allowed_classes' => true]);
        self::assertInstanceOf(AbstractTask::class, $payloadTask);
        self::assertNotNull($payloadTask->getTraceContext(), 'put 时 traceparent 注入 AbstractTask 槽位');

        try {
            self::assertSame(1, $queue->consume());
        } finally {
            try {
                foreach (['peekReady', 'peekDelayed', 'peekBuried'] as $peek) {
                    while (null !== ($left = $pheanstalk->{$peek}())) {
                        $pheanstalk->delete($left);
                    }
                }
            } catch (\Throwable) {
                // 清理失败不影响断言
            }
        }

        $spans = $this->exporter->getSpans();
        self::assertCount(2, $spans, 'publish + process 各一个 span');
        self::assertSame($spans[0]->getTraceId(), $spans[1]->getTraceId(), '消费端接续投递端同一条 trace');
    }

    public function testDbQueueInjectsTraceparentAndConsumerContinuesTrace(): void
    {
        $dsn = (string) (getenv('KUIPER_TEST_MYSQL_DSN') ?: self::DEFAULT_DB_DSN);
        $user = (string) (getenv('KUIPER_TEST_MYSQL_USER') ?: self::DEFAULT_DB_USER);
        $pass = (string) (getenv('KUIPER_TEST_MYSQL_PASS') ?: self::DEFAULT_DB_PASS);
        try {
            $pdo = new \PDO($dsn, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 2]);
            // SELECT 结果集需消费（同 DbQueueTest：exec 不消费 SELECT）
            $pdo->query('SELECT 1')->closeCursor();
        } catch (\PDOException $e) {
            $this->markTestSkipped("MySQL 不可用（{$dsn}）：{$e->getMessage()}");
        }
        $table = 'kuiper_task_trace_'.bin2hex(random_bytes(4));
        $this->createTaskTable($pdo, $table);

        $this->enableTracing();
        $queue = new DbQueue(new Connection($dsn, $user, $pass), $table, ['default'], static fn (): int => 1_700_000_000, new TaskTelemetry());
        $this->registerProcessor($queue, new FooTaskProcessor());

        try {
            $queue->put(new FooTask('traced'));

            // 消费前：payload 列里任务对象的 traceContext 非空
            $row = $pdo->query('SELECT payload FROM '.$table)->fetch(\PDO::FETCH_ASSOC);
            self::assertNotFalse($row);
            $payloadTask = unserialize((string) $row['payload'], ['allowed_classes' => true]);
            self::assertInstanceOf(AbstractTask::class, $payloadTask);
            self::assertNotNull($payloadTask->getTraceContext(), 'put 时 traceparent 注入 AbstractTask 槽位');

            self::assertSame(1, $queue->consume());
        } finally {
            $pdo->exec('DROP TABLE IF EXISTS '.$table);
        }

        $spans = $this->exporter->getSpans();
        self::assertCount(2, $spans, 'publish + process 各一个 span');
        self::assertSame($spans[0]->getTraceId(), $spans[1]->getTraceId(), '消费端接续投递端同一条 trace');
    }

    public function testRedisQueueInjectsTraceparentAndConsumerContinuesTrace(): void
    {
        // 无 redis 扩展时 new \Redis() 抛 Error（非 RedisException），先显式跳过（TODO #59）
        if (!class_exists(\Redis::class)) {
            $this->markTestSkipped('需要 redis 扩展（\Redis 类不存在）');
        }
        $host = (string) (getenv('KUIPER_TEST_REDIS_HOST') ?: '127.0.0.1');
        $port = (int) (getenv('KUIPER_TEST_REDIS_PORT') ?: 6379);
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
        $prefix = 'kuiper-trace-prop-'.bin2hex(random_bytes(4)).':';

        $this->enableTracing();
        $queue = new RedisQueue($redis, $prefix, ['default'], static fn (): int => 1_700_000_000, new TaskTelemetry());
        $this->registerProcessor($queue, new FooTaskProcessor());

        try {
            $queue->put(new FooTask('traced'));

            // 消费前：ready member 的 payload 段里任务对象已携带 traceparent
            // （member = {id}:{ttr}:{attempts}:{reserves}:{timeouts}:{buries}:{kicks}:{payload}）
            $member = (string) $redis->lIndex($prefix.'ready:default', -1);
            $payload = implode(':', \array_slice(explode(':', $member, 8), 7));
            $payloadTask = unserialize($payload, ['allowed_classes' => true]);
            self::assertInstanceOf(AbstractTask::class, $payloadTask);
            self::assertNotNull($payloadTask->getTraceContext(), 'put 时 traceparent 注入 AbstractTask 槽位');

            self::assertSame(1, $queue->consume());
        } finally {
            $iterator = null;
            while (false !== ($keys = $redis->scan($iterator, $prefix.'*', 100))) {
                if ([] !== $keys) {
                    $redis->del(...$keys);
                }
            }
            $redis->close();
        }

        $spans = $this->exporter->getSpans();
        self::assertCount(2, $spans, 'publish + process 各一个 span');
        self::assertSame($spans[0]->getTraceId(), $spans[1]->getTraceId(), '消费端接续投递端同一条 trace');
    }

    private function registerProcessor(AbstractQueue $queue, ProcessorInterface $processor): void
    {
        $queue->setContainer(new class($processor) implements \Psr\Container\ContainerInterface {
            public function __construct(private readonly ProcessorInterface $processor)
            {
            }

            public function get(string $id): mixed
            {
                return $this->processor;
            }

            public function has(string $id): bool
            {
                return true;
            }
        });
        $queue->setLogger(new NullLogger());
        $queue->registerProcessor(FooTask::class, $processor);
    }

    private function enableTracing(): void
    {
        $telemetry = new Telemetry(
            true,
            new TracerProvider(new SimpleSpanProcessor($this->exporter)),
            null,
            null,
            TraceContextPropagator::getInstance(),
            true,
            false,
        );
        Telemetry::setInstance($telemetry);
    }
}
