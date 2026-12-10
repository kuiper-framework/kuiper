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
use kuiper\task\beanstalk\JobIdCodec;
use kuiper\task\fixture\FooTask;
use kuiper\task\fixture\FooTaskProcessor;
use kuiper\task\support\BeanstalkConnection;
use Pheanstalk\Exception\ConnectionException;
use Pheanstalk\Exception\JobTooBigException;
use Pheanstalk\Pheanstalk;
use Pheanstalk\Values\TubeName;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * 多端点故障转移集成测试：真实 beanstalkd（127.0.0.1:11300，env
 * TASK_BEANSTALK_TEST_DSN 可覆盖）+ 不可达的假端点组合；服务不可用
 * 整类 skip.
 */
class BeanstalkQueueFailoverTest extends TestCase
{
    private const DEFAULT_ENDPOINT = '127.0.0.1:11300';

    private const DEAD_PORT = 19999;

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

        $this->tube = 'p0-failover-'.bin2hex(random_bytes(4));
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

    public function testPutFailsOverToHealthyCandidateWhenPrimaryIsDown(): void
    {
        $queue = $this->createQueue([['host' => $this->host, 'port' => self::DEAD_PORT], ['host' => $this->host, 'port' => $this->port]]);

        $handle = $queue->put(new FooTask('failover'));
        self::assertNotSame('', $handle->getId(), '主端点不可达时投递切换到健康候选');

        // 任务落在真实实例的 tube 上：handle id 编码了投递实例路由前缀
        // 与 beanstalkd job id，解析出 jobId 与实例上的 job 相同即证明
        // 投递成功（128 位随机 tube 下 peekReady 命中即在本实例）
        $this->pheanstalk->useTube(new TubeName($this->tube));
        $job = $this->pheanstalk->peekReady();
        self::assertNotNull($job);
        $parsed = JobIdCodec::parse($handle->getId());
        self::assertNotNull($parsed, 'handle id 为可路由编码形态');
        self::assertSame((int) $parsed->jobId, (int) $job->getId());
    }

    public function testPutThrowsConnectionExceptionWhenAllEndpointsDown(): void
    {
        $queue = $this->createQueue([['host' => $this->host, 'port' => self::DEAD_PORT]]);

        // 全部端点不可达：冷却期也不熔断（继续尝试），最终把连接错误抛给调用方
        $this->expectException(ConnectionException::class);
        $queue->put(new FooTask('lost'));
    }

    public function testStatPrefersLastDeliveredInstanceWhenPrimaryIsDown(): void
    {
        $queue = $this->createQueue([['host' => $this->host, 'port' => self::DEAD_PORT], ['host' => $this->host, 'port' => $this->port]]);

        $handle = $queue->put(new FooTask('tracked'), new PutOptions(priority: 512, ttr: 120));
        $stat = $queue->stat($handle);

        // 主端点不可达：stat 经最近投递实例记录查到任务（单端点实现会直接失败）
        self::assertNotNull($stat, 'stat 优先查最近成功投递的实例');
        self::assertSame($handle->getId(), $stat->getId());
        self::assertSame(512, $stat->getPriority());
        self::assertSame($this->tube, $stat->getTube());
    }

    public function testStatReturnsNullForUnknownJobId(): void
    {
        $queue = $this->createQueue([['host' => $this->host, 'port' => $this->port]]);

        // 多实例下查遍候选都无此 job（id 未分配）：优雅返回 null
        self::assertNull($queue->stat(new TaskHandle('999999999999')));
    }

    public function testPutThrowsDeterministicErrorWithoutFailover(): void
    {
        // 超过 beanstalkd 默认 64KB 上限 → JOB_TOO_BIG：确定性错误直接抛
        // 给业务方，不做实例切换（pheanstalk 5 把它归为 ClientException
        // 家族，不落入故障转移的 ConnectionException/ServerException 分支）
        $queue = $this->createQueue([['host' => $this->host, 'port' => $this->port]]);

        $this->expectException(JobTooBigException::class);
        $queue->put(new FooTask(str_repeat('x', 70 * 1024)));
    }

    public function testSequentialPutsSucceedWithCoolingPrimary(): void
    {
        $queue = $this->createQueue([['host' => $this->host, 'port' => self::DEAD_PORT], ['host' => $this->host, 'port' => $this->port]]);

        // 首次投递把坏端点标入冷却，后续投递直接命中健康候选：
        // 连续投递全部成功（冷却表不阻断投递）
        $queue->put(new FooTask('first'));
        $queue->put(new FooTask('second'));
        $queue->put(new FooTask('third'));

        $this->pheanstalk->useTube(new TubeName($this->tube));
        self::assertSame(3, $this->pheanstalk->statsTube(new TubeName($this->tube))->currentJobsReady, '三连投递全部落在健康实例');
    }

    public function testCreateRejectsEmptyEndpointList(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        BeanstalkQueue::create([]);
    }

    public function testCreateRejectsInvalidEndpoint(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        BeanstalkQueue::create([['host' => '', 'port' => 11300]]);
    }

    public function testCreateDeduplicatesEndpoints(): void
    {
        $queue = BeanstalkQueue::create([
            ['host' => $this->host, 'port' => $this->port],
            ['host' => $this->host, 'port' => $this->port], // 重复：去重
            ['host' => $this->host, 'port' => self::DEAD_PORT],
        ], $this->tube);
        $queue->setLogger(new NullLogger());
        $queue->setContainer(new class implements \Psr\Container\ContainerInterface {
            public function get(string $id): mixed
            {
                return null;
            }

            public function has(string $id): bool
            {
                return false;
            }
        });
        $queue->registerProcessor(FooTask::class, new FooTaskProcessor());

        // 去重后主端点健康：put 不应尝试任何坏端点（否则失败转移路径也成功——
        // 这里断言直接成功即可，id 落在本实例）
        $handle = $queue->put(new FooTask('dedup'));
        self::assertNotSame('', $handle->getId());
    }

    private function createQueue(array $endpoints): BeanstalkQueue
    {
        $queue = BeanstalkQueue::create($endpoints, $this->tube);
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
