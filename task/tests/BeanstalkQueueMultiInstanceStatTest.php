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
use Pheanstalk\Pheanstalk;
use Pheanstalk\Values\JobId;
use Pheanstalk\Values\TubeName;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * 跨实例 stat 撞号集成测试：两个真实 beanstalkd 实例（127.0.0.1:11300
 * 与 127.0.0.1:11301，env TASK_BEANSTALK_TEST_DSN / TASK_BEANSTALK_TEST_DSN_2
 * 可覆盖）——beanstalkd job id 每实例独立自增，先用探针 job 追齐两侧
 * 下一 id 构造真实同数字 id 场景，验证：
 *  - 前缀路由：stat 直达投递实例且 peek 校验 payload 摘要，绝不返回
 *    另一实例上同 id 的别的任务（宁可 null 不可错值）；
 *  - 缩容降级：前缀端点不在端点表时扫描候选 + 逐个 peek 校验；
 *  - 老版本裸数字 handle 兼容路径：单实例保留旧扫描、多实例无进程内
 *    投递记录返回 null、有记录时撞号被指纹校验拦下.
 *
 * 任一实例不可用整类 skip.
 */
class BeanstalkQueueMultiInstanceStatTest extends TestCase
{
    private const MAX_ALIGN_PROBES = 50000;

    private string $hostA;

    private int $portA;

    private string $hostB;

    private int $portB;

    private Pheanstalk $endpointA;

    private Pheanstalk $endpointB;

    private string $tube;

    private FooTaskProcessor $processor;

    protected function setUp(): void
    {
        [$this->hostA, $this->portA] = self::parseEndpoint(getenv('TASK_BEANSTALK_TEST_DSN') ?: '127.0.0.1:11300');
        [$this->hostB, $this->portB] = self::parseEndpoint(getenv('TASK_BEANSTALK_TEST_DSN_2') ?: '127.0.0.1:11301');
        $this->endpointA = $this->connectOrSkip($this->hostA, $this->portA, 'A');
        $this->endpointB = $this->connectOrSkip($this->hostB, $this->portB, 'B');

        $this->tube = 'p1-multi-'.bin2hex(random_bytes(4));
        $this->processor = new FooTaskProcessor();
    }

    protected function tearDown(): void
    {
        // setUp 里任一实例不可达会 markTestSkipped（属性未赋值），而 PHPUnit
        // 对 skipped 用例仍会执行 tearDown——isset 对未初始化的 typed 属性
        // 返回 false 而不报错，据此跳过清理（与 BeanstalkQueueTest 等
        // 单实例 beanstalk 测试的守卫一致）
        if (!isset($this->endpointA, $this->endpointB)) {
            return;
        }
        foreach ([$this->endpointA, $this->endpointB] as $pheanstalk) {
            try {
                $pheanstalk->useTube(new TubeName($this->tube));
                foreach (['peekReady', 'peekDelayed', 'peekBuried'] as $peek) {
                    while (null !== ($job = $pheanstalk->{$peek}())) {
                        $pheanstalk->delete($job);
                    }
                }
            } catch (\Throwable) {
                // 清理失败不影响测试结果
            }
        }
    }

    /**
     * 核心撞号场景：两实例同数字 id 上是不同任务，stat 必须返回投递
     * 实例上本任务的状态（前缀直达 + 指纹校验），而不是扫描首中.
     */
    public function testStatRoutesToPutInstanceAndNeverReturnsSameIdJobOnOtherInstance(): void
    {
        $this->alignJobIds();
        $queue = $this->createQueue([[$this->hostA, $this->portA]]);
        $handle = $queue->put(new FooTask('alpha'), new PutOptions(priority: 7));
        $jobId = self::parseJobId($handle);
        // 另一实例放同数字 id 的别的任务（priority 特征值区分身份）
        self::assertSame($jobId, $this->putRaw($this->endpointB, serialize(new FooTask('beta')), 999), '两实例同数字 id');

        $stat = $queue->stat($handle);
        self::assertNotNull($stat, '前缀直达投递实例应命中');
        self::assertSame($handle->getId(), $stat->getId());
        self::assertSame(7, $stat->getPriority(), '返回投递实例上的任务（priority=7），不是另一实例同 id 的任务（priority=999）');
        self::assertSame($this->tube, $stat->getTube());
    }

    /**
     * 投递实例上的任务已消失（消费删除）而另一实例存在同 id 的别的
     * 任务：stat 必须 null——旧实现会静默返回另一实例的错误状态.
     */
    public function testStatReturnsNullWhenRoutedJobIsDeletedDespiteSameIdOnOtherInstance(): void
    {
        $this->alignJobIds();
        $queue = $this->createQueue([[$this->hostA, $this->portA]]);
        $handle = $queue->put(new FooTask('alpha'));
        $jobId = self::parseJobId($handle);
        self::assertSame($jobId, $this->putRaw($this->endpointB, serialize(new FooTask('beta')), 999), '两实例同数字 id');
        $this->deleteJob($this->endpointA, $jobId);

        $stat = $queue->stat($handle);
        self::assertNull($stat, '投递实例查无此 job 时返回 null，不降级扫描（另一实例同 id 是别人的任务）');
    }

    /**
     * 路由实例不可达：降级扫描其余候选，peek 指纹校验拦下同 id 别的
     * 任务.
     */
    public function testStatSkipsSameIdCollisionWhenRoutedEndpointUnreachable(): void
    {
        $this->alignJobIds();
        $deadPort = 19999;
        // put 落到唯一配置端点 A；随后 stat 时 A「不可达」（换用死端口构造）——
        // 同 handle 前缀 hash 对应端点不可达 → 降级扫描
        $queue = $this->createQueue([[$this->hostA, $this->portA]]);
        $handle = $queue->put(new FooTask('alpha'));
        $jobId = self::parseJobId($handle);
        $this->deleteJob($this->endpointA, $jobId);
        self::assertSame($jobId, $this->putRaw($this->endpointB, serialize(new FooTask('beta')), 999), '两实例同数字 id');

        // 端点表里 A 换成不可达端口 + B 真实：降级扫描只查 B，指纹不匹配 → null
        $mixedQueue = $this->createQueue([[$this->hostA, $deadPort], [$this->hostB, $this->portB]]);
        $stat = $mixedQueue->stat($handle);
        self::assertNull($stat, '降级扫描命中同 id 但 payload 指纹不匹配：宁可 null 不可错值');
    }

    /**
     * 缩容场景：前缀端点不在当前端点表 → 降级扫描 + 逐个 peek 校验；
     * 候选上同 id 是别的任务 → null（宁可 null 不可错值）.
     */
    public function testStatReturnsNullWhenRoutedEndpointScaledInAndCollisionExists(): void
    {
        $this->alignJobIds();
        $bothQueue = $this->createQueue([[$this->hostA, $this->portA], [$this->hostB, $this->portB]]);
        $handle = $bothQueue->put(new FooTask('alpha'));
        $jobId = self::parseJobId($handle);
        self::assertSame($jobId, $this->putRaw($this->endpointB, serialize(new FooTask('beta')), 999), '两实例同数字 id');

        // 模拟缩容：当前端点表只剩 B（handle 前缀指向的 A 已下线）
        $scaledInQueue = $this->createQueue([[$this->hostB, $this->portB]]);
        $stat = $scaledInQueue->stat($handle);
        self::assertNull($stat, '前缀端点已缩容 + 候选同 id 指纹不匹配：返回 null');
    }

    /**
     * 缩容场景的方案②兜底：候选上同 id 是同一 payload 的任务时，
     * peek 指纹校验通过、正常返回状态.
     */
    public function testStatFallsBackToVerifiedSamePayloadJobWhenRoutedEndpointScaledIn(): void
    {
        $this->alignJobIds();
        $payload = serialize(new FooTask('same-content'));
        $bothQueue = $this->createQueue([[$this->hostA, $this->portA], [$this->hostB, $this->portB]]);
        $handle = $bothQueue->put(unserialize($payload));
        $jobId = self::parseJobId($handle);
        self::assertSame($jobId, $this->putRaw($this->endpointB, $payload, 512), '两实例同数字 id、同 payload');

        $scaledInQueue = $this->createQueue([[$this->hostB, $this->portB]]);
        $stat = $scaledInQueue->stat($handle);
        self::assertNotNull($stat, '前缀端点缩容但候选存在同 id 同 payload 的任务：降级校验命中');
        self::assertSame(512, $stat->getPriority(), '返回候选实例上同 id 同 payload 任务的状态');
    }

    /**
     * 老版本裸数字 handle + 单实例部署：保持旧扫描行为（单实例无跨
     * 实例撞号风险，完全兼容）.
     */
    public function testLegacyBareNumericHandleKeepsScanOnSingleInstance(): void
    {
        $queue = $this->createQueue([[$this->hostA, $this->portA]]);
        $handle = $queue->put(new FooTask('alpha'));

        $legacyHandle = new TaskHandle(self::parseJobId($handle));
        $stat = $queue->stat($legacyHandle);
        self::assertNotNull($stat, '单实例部署：裸数字老 handle 保持旧扫描行为');
        self::assertSame($this->tube, $stat->getTube());
    }

    /**
     * 老版本裸数字 handle + 多实例部署 + 进程内无投递记录（跨进程
     * stat / 进程重启后）：无法验证同 id 任务身份 → null（旧行为在
     * 此场景就是撞号错值，返回 null 是修复本身）.
     */
    public function testLegacyBareNumericHandleReturnsNullWithoutInProcessPutRecord(): void
    {
        $queue = $this->createQueue([[$this->hostA, $this->portA], [$this->hostB, $this->portB]]);
        $handle = $queue->put(new FooTask('alpha'));

        // 新 queue 实例（进程内投递记录为空，模拟跨进程查询进程）
        $otherProcessQueue = $this->createQueue([[$this->hostA, $this->portA], [$this->hostB, $this->portB]]);
        $stat = $otherProcessQueue->stat(new TaskHandle(self::parseJobId($handle)));
        self::assertNull($stat, '多实例 + 跨进程裸数字 handle 无法验证身份：宁可 null 不可错值');
    }

    /**
     * 兼容路径撞号防护：进程内有投递记录，扫描命中的同 id job 指纹
     * 不匹配（投递实例任务已删、另一实例同 id 是别的任务）→ 跳过 →
     * null.
     */
    public function testLegacyBareNumericHandleWithPutRecordSkipsPayloadCollision(): void
    {
        $this->alignJobIds();
        $queue = $this->createQueue([[$this->hostA, $this->portA], [$this->hostB, $this->portB]]);
        $handle = $queue->put(new FooTask('alpha'));
        $jobId = self::parseJobId($handle);
        $this->deleteJob($this->endpointA, $jobId);
        self::assertSame($jobId, $this->putRaw($this->endpointB, serialize(new FooTask('beta')), 999), '两实例同数字 id');

        $stat = $queue->stat(new TaskHandle((string) $jobId));
        self::assertNull($stat, '兼容路径（进程内有投递记录）：撞号任务被指纹校验拦下');
    }

    /**
     * 兼容路径指纹兜底：进程内有投递记录、投递实例任务已删，但另一
     * 实例同 id 上是同一 payload 的任务 → 校验命中返回.
     */
    public function testLegacyBareNumericHandleWithPutRecordAcceptsVerifiedSamePayloadJob(): void
    {
        $this->alignJobIds();
        $payload = serialize(new FooTask('same-content'));
        $queue = $this->createQueue([[$this->hostA, $this->portA], [$this->hostB, $this->portB]]);
        $handle = $queue->put(unserialize($payload));
        $jobId = self::parseJobId($handle);
        $this->deleteJob($this->endpointA, $jobId);
        self::assertSame($jobId, $this->putRaw($this->endpointB, $payload, 640), '两实例同数字 id、同 payload');

        $stat = $queue->stat(new TaskHandle((string) $jobId));
        self::assertNotNull($stat, '兼容路径：另一实例同 id 同 payload 的任务通过指纹校验');
        self::assertSame(640, $stat->getPriority());
    }

    private static function parseEndpoint(string $dsn): array
    {
        [$host, $port] = explode(':', $dsn);

        return [$host, (int) $port];
    }

    private function connectOrSkip(string $host, int $port, string $label): Pheanstalk
    {
        $conn = @fsockopen($host, $port, $errno, $errstr, 1);
        if (false === $conn) {
            $this->markTestSkipped("beanstalkd 实例 $label 不可用（{$host}:{$port}）：$errstr");
        }
        fclose($conn);

        return BeanstalkConnection::connect($host, $port);
    }

    private function createQueue(array $endpoints): BeanstalkQueue
    {
        $queue = BeanstalkQueue::create(array_map(static fn (array $e): array => ['host' => $e[0], 'port' => $e[1]], $endpoints), $this->tube);
        $queue->setContainer($this->createContainer());
        $queue->setLogger(new NullLogger());
        $queue->registerProcessor(FooTask::class, $this->processor);

        return $queue;
    }

    private function createContainer(): ContainerInterface
    {
        return new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                throw new \RuntimeException("Service not found: {$id}");
            }

            public function has(string $id): bool
            {
                return false;
            }
        };
    }

    /**
     * 探针 job 追齐两实例的下一 job id（beanstalkd id 每实例独立自增，
     * put+delete 后 id 序列永久 +1，无残留）.
     */
    private function alignJobIds(): void
    {
        $idA = $this->putProbe($this->endpointA);
        $idB = $this->putProbe($this->endpointB);
        $probes = 0;
        while ($idA !== $idB) {
            if ($idA < $idB) {
                $idA = $this->putProbe($this->endpointA);
            } else {
                $idB = $this->putProbe($this->endpointB);
            }
            if (++$probes > self::MAX_ALIGN_PROBES) {
                self::fail('探针追齐超过 '.self::MAX_ALIGN_PROBES.' 次（两侧 id 差距异常）');
            }
        }
    }

    private function putProbe(Pheanstalk $pheanstalk): int
    {
        $pheanstalk->useTube(new TubeName($this->tube));
        $job = $pheanstalk->put('x', 1024, 0, 1);
        $pheanstalk->delete($job);

        return (int) $job->getId();
    }

    /**
     * 直接向实例投递原始 payload（构造同 id 对照任务），返回其数字 id.
     */
    private function putRaw(Pheanstalk $pheanstalk, string $payload, int $priority): string
    {
        $pheanstalk->useTube(new TubeName($this->tube));
        $job = $pheanstalk->put($payload, $priority, 0, 60);

        return (string) $job->getId();
    }

    private function deleteJob(Pheanstalk $pheanstalk, string $jobId): void
    {
        $pheanstalk->delete($pheanstalk->peek(new JobId((int) $jobId)));
    }

    private static function parseJobId(TaskHandle $handle): string
    {
        $parsed = JobIdCodec::parse($handle->getId());
        self::assertNotNull($parsed, 'put 返回的 handle 应是可路由编码 id');

        return $parsed->jobId;
    }
}
