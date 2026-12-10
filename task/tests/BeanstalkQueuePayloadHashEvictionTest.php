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
use kuiper\task\fixture\FooTask;
use kuiper\task\fixture\FooTaskProcessor;
use kuiper\task\support\BeanstalkConnection;
use Pheanstalk\Pheanstalk;
use Pheanstalk\Values\TubeName;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * beanstalkd 投递记录淘汰回归测试（跑真实 beanstalkd，服务不可用整类 skip）.
 *
 * `putPayloadHashes` 是「裸数字 handle」兼容路径做 job 身份校验的进程内
 * 记录（beanstalkd job id => payload 摘要），容量上限 1024 条，超限按 FIFO
 * 淘汰最旧一条。
 *
 * 修复前用 `array_shift()` 淘汰：键是 `(string) $jobId` 隐式转成的**整数键**，
 * array_shift 会把剩余整数键整体重新编号（n → n-1）——存量记录按 id 全部
 * 查不到（或查到别人的摘要）：
 *  - 多端点形态：statLegacy 查不到记录 → 恒返回 null；
 *  - 单端点形态：退化为不校验身份的 scanUnverified（可能返回同 id 的别的任务）.
 *
 * 修复后只 unset 最旧一条（array_key_first），键不动.
 */
class BeanstalkQueuePayloadHashEvictionTest extends TestCase
{
    private const DEFAULT_ENDPOINT = '127.0.0.1:11300';

    /**
     * 与 BeanstalkQueue::PAYLOAD_HASH_MAP_LIMIT 一致.
     */
    private const MAP_LIMIT = 1024;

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

        $this->tube = 'p1-evict-'.bin2hex(random_bytes(4));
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

    public function testEvictionKeepsSurvivingRecordsAddressableByJobId(): void
    {
        $queue = $this->createQueue();
        // 投递上限 + 1 条：触发一次淘汰（淘汰最旧一条）
        $ids = [];
        for ($i = 0; $i <= self::MAP_LIMIT; ++$i) {
            $handle = $queue->put(new FooTask('task-'.$i));
            // 可路由 id 形如 e{端点hash}:{jobId}:{摘要}，取中间的裸 jobId
            $ids[$i] = explode(':', $handle->getId())[1];
        }

        $hashes = $this->putPayloadHashes($queue);
        self::assertCount(self::MAP_LIMIT, $hashes, '淘汰后仍保持容量上限');

        // 最旧一条被淘汰，其余全部按原 jobId 可查（修复前整数键整体重编号：
        // 键 n 变成 n-1，存活记录按 id 查不到或查到别人的摘要）
        self::assertArrayNotHasKey((int) $ids[0], $hashes, '最旧一条按 FIFO 淘汰');
        for ($i = 1; $i <= self::MAP_LIMIT; ++$i) {
            self::assertArrayHasKey((int) $ids[$i], $hashes, "第 {$i} 条投递记录仍可按 jobId 查到");
        }
    }

    public function testLegacyStatStillVerifiesIdentityAfterEviction(): void
    {
        // 多端点形态（第二端点故意不可达）：兼容路径查不到记录时返回 null
        // 而不是降级为不校验身份——所以记录被重编号会直接表现为 stat null
        $queue = $this->createQueue([['host' => '127.0.0.1', 'port' => 1]]);
        $handles = [];
        for ($i = 0; $i <= self::MAP_LIMIT; ++$i) {
            $handles[$i] = $queue->put(new FooTask('task-'.$i));
        }
        // 取中段的一条（早已不是最新，也不是被淘汰的最旧）
        $legacy = new TaskHandle(explode(':', $handles[500]->getId())[1]);

        $stat = $queue->stat($legacy);

        self::assertNotNull($stat, '淘汰后存量记录仍按 jobId 命中身份校验，stat 不为 null');
        self::assertSame('ready', $stat->getState());
    }

    /**
     * @return array<int|string, string>
     */
    private function putPayloadHashes(BeanstalkQueue $queue): array
    {
        $property = new \ReflectionProperty(BeanstalkQueue::class, 'putPayloadHashes');

        /** @var array<int|string, string> $hashes */
        $hashes = $property->getValue($queue);

        return $hashes;
    }

    /**
     * @param array<int, array{host: string, port: int}> $failover
     */
    private function createQueue(array $failover = []): BeanstalkQueue
    {
        $queue = new BeanstalkQueue($this->host, $this->port, $this->tube, $failover);
        $queue->setContainer(new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                throw new \RuntimeException('no processor needed');
            }

            public function has(string $id): bool
            {
                return false;
            }
        });
        $queue->setLogger(new NullLogger());
        $queue->registerProcessor(FooTask::class, new FooTaskProcessor());

        return $queue;
    }
}
