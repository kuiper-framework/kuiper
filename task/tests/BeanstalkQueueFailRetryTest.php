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
use kuiper\task\fixture\FooTask;
use kuiper\task\fixture\FooTaskProcessor;
use kuiper\task\support\BeanstalkConnection;
use kuiper\task\support\Wait;
use Pheanstalk\Pheanstalk;
use Pheanstalk\Values\TubeName;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * FailStrategy RETRY 集成测试：普通异常（非 RetryException）在
 * failRetry 开启时按 releases 指数退避重投、超限 bury（真实 beanstalkd，
 * 服务不可用整类 skip）.
 */
class BeanstalkQueueFailRetryTest extends TestCase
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

        $this->tube = 'p0-failretry-'.bin2hex(random_bytes(4));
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

    public function testUnhandledExceptionReleasesWithBackoffThenBuries(): void
    {
        $queue = $this->createQueue(new FailRetry(maxRetries: 1, base: 2, cap: 60));
        $queue->registerProcessor(FooTask::class, new class implements ProcessorInterface {
            public function process(TaskInterface $task)
            {
                throw new \RuntimeException('transient failure');
            }
        });
        $handle = $queue->put(new FooTask('flaky'));

        // 第 1 轮：releases=0 <= maxRetries 1 → release（退避 base × 2⁰ = 2s，
        // > reserve 超时 1s，不会在同一 consume 循环内被重取）
        self::assertSame(0, $queue->consume(), '普通异常重试不计处理数');
        $stat = $queue->stat($handle);
        self::assertNotNull($stat);
        self::assertSame(1, $stat->getReleases(), '普通异常映射 release');
        self::assertSame('delayed', $stat->getState(), '指数退避 delay 进 delayed');

        // 退避到期：第 2 轮 releases=1 <= 1 → 继续 release（退避 base × 2¹ = 4s）
        // 条件轮询等退避到期（delayed → ready），不赌固定 sleep 的时序——
        // CI 慢机上 sleep(2) 期间任务可能已到期（2s 边界被跨过），固定
        // sleep 断言会随负载漂移
        self::assertTrue(
            Wait::until(fn (): bool => 'ready' === $queue->stat($handle)?->getState(), 15.0),
            'release 退避 2s 后任务应回到 ready',
        );
        self::assertSame(0, $queue->consume());
        $stat = $queue->stat($handle);
        self::assertNotNull($stat);
        self::assertSame(2, $stat->getReleases());

        // 退避到期：第 3 轮 releases=2 > maxRetries 1 → bury（毒任务兜底）
        self::assertTrue(
            Wait::until(fn (): bool => 'ready' === $queue->stat($handle)?->getState(), 15.0),
            '第二次 release 退避后任务回到 ready',
        );
        self::assertSame(0, $queue->consume());
        $stat = $queue->stat($handle);
        self::assertNotNull($stat);
        self::assertSame('buried', $stat->getState(), 'releases 超过 maxRetries 后 bury');
    }

    private function createQueue(?FailRetry $failRetry): BeanstalkQueue
    {
        $queue = BeanstalkQueue::create([['host' => $this->host, 'port' => $this->port]], $this->tube, 5, $failRetry);
        $queue->setContainer(new class implements \Psr\Container\ContainerInterface {
            public function get(string $id): mixed
            {
                return new FooTaskProcessor();
            }

            public function has(string $id): bool
            {
                return true;
            }
        });
        $queue->setLogger(new NullLogger());
        $queue->registerProcessor(FooTask::class, new FooTaskProcessor());

        return $queue;
    }
}
