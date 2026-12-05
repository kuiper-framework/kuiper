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

use kuiper\otel\Telemetry;
use kuiper\task\fixture\FooTask;
use kuiper\task\fixture\FooTaskProcessor;
use kuiper\task\telemetry\TaskTelemetry;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Pheanstalk\Pheanstalk;
use Pheanstalk\Values\TubeName;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * traceparent 跨进程链路测试：put 端注入 AbstractTask traceContext 槽位
 * （serialize 自然携带）→ 消费端提取接续同一 trace（publish 与 process
 * span 同 traceId）。file 驱动全程本地；beanstalkd 驱动需真实服务
 * （不可用 skip）.
 */
class TaskTracePropagationTest extends TestCase
{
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
        $pheanstalk = Pheanstalk::create('127.0.0.1', 11300);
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
