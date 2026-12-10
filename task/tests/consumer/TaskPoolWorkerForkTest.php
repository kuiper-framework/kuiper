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

namespace kuiper\task\consumer;

use kuiper\task\beanstalk\BeanstalkQueue;
use kuiper\task\ConsumerInterface;
use kuiper\task\fixture\FooTask;
use kuiper\task\ProcessorInterface;
use kuiper\task\support\BeanstalkConnection;
use kuiper\task\support\Wait;
use kuiper\task\TaskInterface;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * 消费编排池 fork 集成测试：真实 beanstalkd + pcntl fork——worker 子
 * 进程消费任务落结果文件、健康文件持续刷新、SIGTERM 优雅退出
 * （退出码 0）。服务或 pcntl 不可用整类 skip.
 */
class TaskPoolWorkerForkTest extends TestCase
{
    private string $tube;

    private string $resultFile;

    private string $healthFile;

    private ProcessorInterface $processor;

    protected function setUp(): void
    {
        $conn = @fsockopen('127.0.0.1', 11300, $errno, $errstr, 1);
        if (false === $conn) {
            $this->markTestSkipped("beanstalkd 不可用：$errstr");
        }
        fclose($conn);
        if (!\function_exists('pcntl_fork')) {
            $this->markTestSkipped('需要 ext-pcntl 验证 fork 与优雅退出');
        }

        $dir = sys_get_temp_dir().'/kuiper-pool-fork-test-'.getmypid();
        @mkdir($dir, 0777, true);
        $this->tube = 'p0-pool-'.bin2hex(random_bytes(4));
        $this->resultFile = $dir.'/result-'.bin2hex(random_bytes(4)).'.json';
        $this->healthFile = $dir.'/health-'.bin2hex(random_bytes(4));
        // fork 前创建处理器实例（无连接资源，fork 继承安全）
        $this->processor = new class($this->resultFile) implements ProcessorInterface {
            public function __construct(private readonly string $resultFile)
            {
            }

            public function process(TaskInterface $task)
            {
                file_put_contents($this->resultFile, json_encode([
                    'arg' => $task->arg,
                    'pid' => getmypid(),
                ], JSON_THROW_ON_ERROR));
            }
        };
    }

    protected function tearDown(): void
    {
        // 清空测试 tube 的残留任务
        try {
            $pheanstalk = BeanstalkConnection::connect('127.0.0.1', 11300);
            $pheanstalk->useTube(new \Pheanstalk\Values\TubeName($this->tube));
            foreach (['peekReady', 'peekDelayed', 'peekBuried'] as $peek) {
                while (null !== ($job = $pheanstalk->{$peek}())) {
                    $pheanstalk->delete($job);
                }
            }
        } catch (\Throwable) {
        }
    }

    public function testForkedWorkerConsumesTaskThenStopsGracefullyOnSigterm(): void
    {
        $slot = new WorkerSlot(1, $this->tube, '127.0.0.1', 11300);
        $option = new PoolOption('default');
        $option->setEndpoints([['host' => '127.0.0.1', 'port' => 11300]]);
        $option->setHealthFile($this->healthFile);
        $option->setMaxJobRequest(1000);
        $option->setSleepInterval(1);

        $pid = pcntl_fork();
        if (-1 === $pid) {
            $this->fail('fork 失败');
        }
        if (0 === $pid) {
            // 子进程：worker 主循环（不复返——exit 前不执行任何测试代码）
            try {
                $worker = new PoolWorker($slot, $this->createFactory(), $option, new NullLogger());
                $worker->run();
                exit(0);
            } catch (\Throwable $e) {
                file_put_contents($this->resultFile.'.err', (string) $e);
                exit(70);
            }
        }

        // 父进程：投递任务
        $queue = new BeanstalkQueue('127.0.0.1', 11300, $this->tube);
        $queue->setContainer($this->createContainer());
        $queue->setLogger(new NullLogger());
        $queue->registerProcessor(FooTask::class, $this->processor);
        $queue->put(new FooTask('pool-fork'));

        // worker 消费任务（结果文件出现）
        $deadline = microtime(true) + 15.0;
        $result = null;
        while (microtime(true) < $deadline) {
            if (is_file($this->resultFile)) {
                $result = json_decode((string) file_get_contents($this->resultFile), true);
                break;
            }
            usleep(100_000);
        }
        self::assertNotNull($result, 'fork 的 worker 消费了任务，输出: '.var_export(is_file($this->resultFile), true));
        self::assertSame('pool-fork', $result['arg']);
        self::assertNotSame(getmypid(), $result['pid'], '任务在 fork 的子进程内处理');

        // SIGTERM 优雅退出：当前任务已处理完，退出码 0
        posix_kill($pid, SIGTERM);
        // 有界等待：pcntl_waitpid() 默认阻塞，worker 不响应 SIGTERM 时
        // （CI 慢机上 fork 出的 worker 与 phpunit 抢同一对核、迟迟不调度）
        // 就是无限等待，整个 unit 套件随之挂死——改为 WNOHANG 轮询 + 超时
        // 升级 SIGKILL，保证父进程一定收尾
        [$exited, $status] = Wait::childExit($pid, 15.0);
        self::assertTrue($exited, 'worker 在 15s 内响应 SIGTERM 退出');
        self::assertTrue(pcntl_wifexited($status), 'worker 正常退出（非信号终止）');
        self::assertSame(0, pcntl_wexitstatus($status), 'SIGTERM 优雅退出退出码 0');

        // 健康文件在 worker 循环中被持续刷新
        self::assertFileExists($this->healthFile, 'worker 就绪与每次消费后刷新健康文件');
        self::assertLessThanOrEqual(HealthFile::STALENESS_LIMIT, time() - (int) HealthFile::lastTouch($this->healthFile));
    }

    private function createFactory(): ConsumerFactoryInterface
    {
        $processor = $this->processor;

        return new class($processor) implements ConsumerFactoryInterface {
            public function __construct(private readonly ProcessorInterface $processor)
            {
            }

            public function create(string $tube, string $host, int $port): ConsumerInterface
            {
                // worker 子进程内构造（fork 后）：连接不跨进程继承
                $queue = new BeanstalkQueue($host, $port, $tube);
                $queue->setContainer(new class($this->processor) implements ContainerInterface {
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
                $queue->registerProcessor(FooTask::class, $this->processor);

                return $queue;
            }
        };
    }

    private function createContainer(): ContainerInterface
    {
        return new class($this->processor) implements ContainerInterface {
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
        };
    }
}
