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
use kuiper\task\beanstalk\FailRetry;
use kuiper\task\exception\RetryException;
use kuiper\task\fixture\FooTask;
use kuiper\task\support\BeanstalkConnection;
use Pheanstalk\Pheanstalk;
use Pheanstalk\Values\Job as BeanstalkJob;
use Pheanstalk\Values\JobId;
use Pheanstalk\Values\TubeName;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\AbstractLogger;

/**
 * beanstalkd 租约丢失（处理耗时 > TTR）回归测试：跑真实 beanstalkd
 * （127.0.0.1:11300，env TASK_BEANSTALK_TEST_DSN 可覆盖），服务不可用
 * 整类 skip.
 *
 * 触发后的服务端状态：本连接不再持有 reserved 所有权、job 被另一消费者
 * 持有（或已被其删除）——beanstalkd 对非持有者的 delete / bury / release
 * 一律回 NOT_FOUND，pheanstalk 抛
 * {@see \Pheanstalk\Exception\JobNotFoundException}：
 *  - 修复前：成功路径 delete 抛错落进普通失败分支 → 再 bury 又抛 →
 *    冒泡出 consume()（task-worker 崩溃循环 / pool 形态 worker exit(1)），
 *    且任务已被他人取走执行（重复执行）；
 *  - 修复后：成功路径记 warning + telemetry lease-lost + 返回 false，
 *    失败处置路径（bury / release / statsJob）降级为仅记录，不冒泡.
 *
 * 制造该状态的两条路径：
 *  - {@see stealJob()}（确定性）：处理器内由持有连接把 job 放回 ready，
 *    另一连接 reserve（可选删除）——与 TTR 到期后的服务端状态等价；
 *  - {@see stealJobByTtr()}（真实 TTR）：另一连接先阻塞在
 *    reserve-with-timeout 上，等服务端在 TTR 到期时把 job 交给它。
 *    beanstalkd 的到期回收时机依赖服务端事件循环，本机环境下非确定性，
 *    因此该用例在多次尝试仍拿不到 job 时 skip 而不失败.
 */
class BeanstalkQueueLeaseLostTest extends TestCase
{
    private const DEFAULT_ENDPOINT = '127.0.0.1:11300';

    private string $host;

    private int $port;

    private string $tube;

    private Pheanstalk $pheanstalk;

    private ?BeanstalkQueue $queue = null;

    /**
     * 「另一消费者」连接：处理器内 reserve 走它；实例属性持有引用
     * （连接关闭会让 reserved job 回到 ready，本连接的处置就不算租约丢失）.
     */
    private ?Pheanstalk $other = null;

    private ?BeanstalkJob $stolenJob = null;

    /**
     * 真实 TTR 路径下持有 reservation 的裸 socket 连接.
     *
     * @var resource|null
     */
    private $stealSocket;

    private ?string $stealSocketJobId = null;

    private RecordingLeaseLogger $logger;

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

        $this->tube = 'p1-lease-'.bin2hex(random_bytes(4));
        $this->pheanstalk = BeanstalkConnection::connect($this->host, $this->port);
        $this->logger = new RecordingLeaseLogger();
        $this->queue = null;
        $this->other = null;
        $this->stolenJob = null;
        $this->stealSocket = null;
        $this->stealSocketJobId = null;
    }

    protected function tearDown(): void
    {
        // 先放掉「另一消费者」持有的 job，再清空 tube 残留
        try {
            if (null !== $this->stolenJob && null !== $this->other) {
                $this->other->delete($this->stolenJob);
            }
        } catch (\Throwable) {
            // 清理失败不影响测试结果
        }
        $this->stolenJob = null;
        $this->other = null;
        if (\is_resource($this->stealSocket)) {
            if (null !== $this->stealSocketJobId) {
                @fwrite($this->stealSocket, "delete {$this->stealSocketJobId}\r\n");
            }
            @fclose($this->stealSocket);
        }
        $this->stealSocket = null;
        $this->stealSocketJobId = null;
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

    public function testSuccessPathLeaseLostDoesNotCrashAndDoesNotBury(): void
    {
        $queue = $this->createQueue($this->processor(fn (FooTask $task) => $this->stealJob($task, false)));
        $queue->put(new FooTask('slow'), new PutOptions(ttr: 60));

        // 修复前：delete 抛 JobNotFoundException → 落入普通失败分支 → bury 再抛 → 冒泡
        $processed = $queue->consume();

        self::assertSame(0, $processed, '租约丢失：本次结果作废，不计为已处理');
        self::assertTrue($this->logger->hasWarningThatContains('lease lost'), '记 warning');
        self::assertNull($this->peek('peekBuried'), '不 bury（任务已被另一消费者持有）');
        // 任务仍在（未被本连接误删）：由另一消费者放回 ready 后可 peek 到
        self::assertNotNull($this->other, '另一消费者连接仍在');
        $this->other->release($this->stolenJob, 1024, 0);
        self::assertNotNull($this->peek('peekReady'), '任务完好，仍在队列中由他人重跑（at-least-once）');
    }

    public function testRetryPathLeaseLostDoesNotCrash(): void
    {
        // job 被另一消费者取走并删除 → statsJob 回 NOT_FOUND
        $queue = $this->createQueue($this->processor(function (FooTask $task): void {
            $this->stealJob($task, true);

            throw new RetryException(0, 3);
        }));
        $queue->put(new FooTask('slow-retry'), new PutOptions(ttr: 60));

        $processed = $queue->consume();

        self::assertSame(0, $processed);
        self::assertTrue($this->logger->hasWarningThatContains('lease lost'), 'statsJob 租约丢失记 warning');
        self::assertNull($this->peek('peekReady'), '任务已被另一消费者删除，不重投不 bury');
        self::assertNull($this->peek('peekBuried'));
    }

    public function testFailurePathBuryLeaseLostDoesNotCrash(): void
    {
        $queue = $this->createQueue($this->processor(function (FooTask $task): void {
            $this->stealJob($task, false);

            throw new \RuntimeException('boom');
        }));
        $queue->put(new FooTask('slow-fail'), new PutOptions(ttr: 60));

        // 修复前：bury 抛 JobNotFoundException 冒泡出 consume()
        $processed = $queue->consume();

        self::assertSame(0, $processed);
        self::assertTrue($this->logger->hasWarningThatContains('lease lost'));
        self::assertNull($this->peek('peekBuried'), 'bury 降级为仅记录：任务未进 buried');
        self::assertNotNull($this->other);
        $this->other->release($this->stolenJob, 1024, 0);
        self::assertNotNull($this->peek('peekReady'), '任务完好');
    }

    public function testFailRetryPathLeaseLostDoesNotCrash(): void
    {
        // failRetry 开启：判定用的 statsJob 在 job 消失时回 NOT_FOUND
        $queue = $this->createQueue($this->processor(function (FooTask $task): void {
            $this->stealJob($task, true);

            throw new \RuntimeException('boom');
        }), new FailRetry(maxRetries: 5, base: 1));
        $queue->put(new FooTask('slow-failretry'), new PutOptions(ttr: 60));

        $processed = $queue->consume();

        self::assertSame(0, $processed);
        self::assertTrue($this->logger->hasWarningThatContains('lease lost'));
        self::assertNull($this->peek('peekDelayed'), '不 release 重投');
        self::assertNull($this->peek('peekBuried'), '不 bury');
    }

    public function testSuccessPathLeaseLostByRealTtrExpiry(): void
    {
        // 真实 TTR 到期：另一连接阻塞在 reserve 上等服务端把 job 交出来。
        // 服务端到期回收时机非确定性（见类注释），拿不到就重试，仍不行则 skip.
        $stolen = false;
        for ($attempt = 0; $attempt < 3 && !$stolen; ++$attempt) {
            $this->resetLeaseState();
            $queue = $this->createQueue($this->processor(function (FooTask $task) use (&$stolen): void {
                $stolen = $this->stealJobByTtr();
            }));
            $queue->put(new FooTask('slow-ttr'), new PutOptions(ttr: 1));
            $processed = $queue->consume();
            if ($stolen) {
                self::assertSame(0, $processed, '租约丢失：本次结果作废');
                self::assertTrue($this->logger->hasWarningThatContains('lease lost'));
                self::assertNull($this->peek('peekBuried'), '不 bury');
            }
        }
        if (!$stolen) {
            $this->markTestSkipped('beanstalkd 未在 TTR 到期后把 job 交给阻塞的 reserve（服务端到期回收时机非确定性）');
        }
    }

    /**
     * 确定性制造租约丢失：持有连接把 job 放回 ready（等价于服务端 TTR
     * 到期回收），另一连接 reserve 走（$delete=true 时顺带删除，触发
     * statsJob 的 NOT_FOUND）.
     */
    private function stealJob(FooTask $task, bool $delete): void
    {
        $this->ownerConnection()->release(new JobId($task->getTaskId()), 1024, 0);
        $other = BeanstalkConnection::connect($this->host, $this->port);
        $other->watch(new TubeName($this->tube));
        $job = $other->reserveWithTimeout(2);
        self::assertNotNull($job, '另一消费者应取走放回 ready 的任务');
        $this->other = $other;
        $this->stolenJob = $job;
        if ($delete) {
            $other->delete($job);
            $this->stolenJob = null;
        }
    }

    /**
     * 真实 TTR 路径：另一连接阻塞在 reserve-with-timeout 上，等服务端在
     * TTR 到期时把 job 交给它。返回是否真的拿到.
     *
     * 拿到后由裸 socket 持有 reservation（连接存活期间有效），本连接的
     * delete / bury / release 即回 NOT_FOUND.
     */
    private function stealJobByTtr(): bool
    {
        $sock = @stream_socket_client("tcp://{$this->host}:{$this->port}", $errno, $errstr, 2);
        if (false === $sock) {
            return false;
        }
        // 非阻塞 + 有界轮询：stream_socket_client() 的 timeout 参数只约束
        // 连接建立，不约束后续读——阻塞模式下服务端不响应（CI 慢机上
        // beanstalkd 容器与 phpunit 抢同一对核而迟迟不调度、端口映射异常）
        // 时 fgets() 会永久挂住，整个 unit 套件随之挂死（job 长时间
        // in_progress 且无任何新输出：PHPUnit 逐字符写进度，挂死前一个
        // 字符都写不出来）。这里改为非阻塞读 + deadline 轮询。
        stream_set_blocking($sock, false);
        @fwrite($sock, "watch {$this->tube}\r\nignore default\r\nreserve-with-timeout 5\r\n");

        // ttr=1 秒后服务端即回收 job 交给阻塞的 reserve；deadline 4s 是 4 倍
        // 余量（CI 慢机上回收+事件循环延迟 <2s）——此前 12s 在慢环境会让
        // 3 次尝试最坏空耗 ~36s，是 unit suite 在 CI 被时间敏感用例放大的
        // 来源之一
        $deadline = microtime(true) + 4;
        $buffer = '';
        $reserved = null;
        while (microtime(true) < $deadline && null === $reserved) {
            $chunk = @fread($sock, 8192);
            if (is_string($chunk) && '' !== $chunk) {
                $buffer .= $chunk;
                // 按行解析：watch / ignore 的确认行（WATCHING）与 RESERVED
                // 行可能落在同一批数据里，必须逐行拆分而非固定读两次
                while (false !== ($pos = strpos($buffer, "\r\n"))) {
                    $line = substr($buffer, 0, $pos);
                    $buffer = substr($buffer, $pos + 2);
                    if (str_starts_with($line, 'RESERVED')) {
                        $reserved = $line;
                        break;
                    }
                }
            }
            if (null === $reserved) {
                usleep(50000);
            }
        }
        if (null === $reserved) {
            @fclose($sock);

            return false;
        }
        [, $id, $bytes] = explode(' ', trim($reserved));
        // 读掉 payload（+ 结尾 \r\n）——同样有界，避免服务端半截响应时挂死
        $need = (int) $bytes + 2;
        $payloadDeadline = microtime(true) + 2;
        while (strlen($buffer) < $need && microtime(true) < $payloadDeadline) {
            $chunk = @fread($sock, $need - strlen($buffer));
            if (is_string($chunk) && '' !== $chunk) {
                $buffer .= $chunk;
                continue;
            }
            usleep(20000);
        }
        $this->stealSocket = $sock;
        $this->stealSocketJobId = $id;

        return true;
    }

    /**
     * 队列内部消费连接（持有 reserved 所有权的那条）.
     */
    private function ownerConnection(): Pheanstalk
    {
        self::assertNotNull($this->queue);
        $property = new \ReflectionProperty(BeanstalkQueue::class, 'connections');

        /** @var array<string, Pheanstalk> $connections */
        $connections = $property->getValue($this->queue);
        $owner = end($connections);
        self::assertInstanceOf(Pheanstalk::class, $owner, '消费连接已建立');

        return $owner;
    }

    private function resetLeaseState(): void
    {
        if (\is_resource($this->stealSocket)) {
            if (null !== $this->stealSocketJobId) {
                @fwrite($this->stealSocket, "delete {$this->stealSocketJobId}\r\n");
            }
            @fclose($this->stealSocket);
        }
        $this->stealSocket = null;
        $this->stealSocketJobId = null;
        $this->other = null;
        $this->stolenJob = null;
        $this->logger = new RecordingLeaseLogger();
    }

    /**
     * peek 指定状态（peek 走连接的 use tube，先切到本用例的随机 tube）.
     */
    private function peek(string $method): ?BeanstalkJob
    {
        $this->pheanstalk->useTube(new TubeName($this->tube));

        return $this->pheanstalk->{$method}();
    }

    private function processor(\Closure $during): ProcessorInterface
    {
        return new class($during) implements ProcessorInterface {
            public function __construct(private readonly \Closure $during)
            {
            }

            public function process(TaskInterface $task)
            {
                \assert($task instanceof FooTask);
                ($this->during)($task);

                return null;
            }
        };
    }

    private function createQueue(ProcessorInterface $processor, ?FailRetry $failRetry = null): BeanstalkQueue
    {
        $queue = new BeanstalkQueue($this->host, $this->port, $this->tube, [], 5, $failRetry);
        $queue->setContainer(new class($processor) implements ContainerInterface {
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
        $queue->setLogger($this->logger);
        $queue->registerProcessor(FooTask::class, $processor);
        $this->queue = $queue;

        return $queue;
    }
}

/**
 * 记录型 logger：断言租约丢失 warning.
 */
class RecordingLeaseLogger extends AbstractLogger
{
    /**
     * @var list<string>
     */
    public array $warnings = [];

    /**
     * @param string|\Stringable $message
     */
    public function log(mixed $level, $message, array $context = []): void
    {
        if ('warning' === $level) {
            $this->warnings[] = (string) $message;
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
}
