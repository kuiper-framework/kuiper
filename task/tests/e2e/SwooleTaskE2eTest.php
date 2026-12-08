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

use kuiper\task\e2e\TaskE2ePorts;
use kuiper\task\e2e\TaskE2eVendorDir;
use PHPUnit\Framework\TestCase;

/**
 * swoole 服务器形态端到端：SERVER_MODE=swoole 起真实 Swoole\Http\Server.
 *
 * 场景一（任务端到端 + WorkerStartEvent 挂 Timer）：
 *   SWOOLE_TASK_WORKER_NUM=1，HTTP 侧投递任务 → task worker 独立容器内
 *   执行处理器（落结果文件断言）；task worker 的 WorkerStartEvent 监听器
 *   启动 Swoole\Timer::tick 心跳（tick 文件行数断言）。
 *
 * 场景二（二期驱动选择回归）：
 *   SWOOLE_TASK_WORKER_NUM 未设置：HTTP 正常服务，swoole 驱动零介入
 *   （server 不开 task worker），文件驱动兜底接管 QueueInterface——
 *   /task 投递写队列文件（异步消费）.
 */
class SwooleTaskE2eTest extends TestCase
{
    private const HOST = '127.0.0.1';

    /** 端口 = KUIPER_TASK_E2E_PORT_BASE（默认 18193）+ 0 */
    private const OFFSET_TASK_ENABLED = 0;

    /** 端口 = KUIPER_TASK_E2E_PORT_BASE（默认 18193）+ 1 */
    private const OFFSET_TASK_DISABLED = 1;

    /**
     * @var list<array{proc: resource, dir: string}>
     */
    private array $servers = [];

    protected function setUp(): void
    {
        if (!\extension_loaded('swoole')) {
            $this->markTestSkipped('需要 ext-swoole 扩展');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            proc_terminate($server['proc']);
            @proc_close($server['proc']);
        }
        $this->servers = [];
    }

    public function testTaskWorkerExecutesHttpSubmittedTaskAndTimerTick(): void
    {
        $port = TaskE2ePorts::port(self::OFFSET_TASK_ENABLED);
        $fixture = $this->startServer($port, true);
        $dir = $fixture['dir'];

        try {
            // 1. HTTP 侧投递任务
            $response = $this->http($port, 'POST', '/task');
            self::assertSame(200, $response['status'], '投递接口返回 200，server 输出: '.$this->dumpServerOutput($dir));
            $taskId = json_decode($response['body'], true)['taskId'] ?? null;
            self::assertIsString($taskId, '投递返回 TaskHandle id（字符串形态）');
            self::assertGreaterThanOrEqual(0, (int) $taskId);

            // 2. task worker 独立容器执行处理器（落结果文件）
            $result = $this->pollFor(static fn (): ?array => \file_exists($dir.'/task-result.json')
                ? json_decode((string) file_get_contents($dir.'/task-result.json'), true)
                : null, 10.0);
            self::assertNotNull($result, 'task worker 未执行任务，server 输出: '.$this->dumpServerOutput($dir));
            self::assertSame('hello-from-http', $result['message'], '任务对象跨进程送达');
            self::assertSame((int) $taskId, $result['taskId'], 'TaskHandle id 与 task worker 侧 taskId 同源');
            self::assertSame(0, $result['fromWorkerId'], '来源 worker 是 HTTP worker 0');

            // 3. WorkerStartEvent 挂 Timer：task worker 每 200ms tick
            // （轮询等到第二次 tick，避免读到首次写入即返回的竞态）
            $ticks = $this->pollFor(static function () use ($dir): ?int {
                $content = \file_exists($dir.'/timer-ticks.log') ? (string) file_get_contents($dir.'/timer-ticks.log') : '';
                $lines = substr_count($content, "\n");

                return $lines >= 2 ? $lines : null;
            }, 10.0);
            self::assertNotNull($ticks, 'WorkerStartEvent 监听器未启动 Timer');
            self::assertGreaterThanOrEqual(2, $ticks, 'Timer 至少 tick 两次');
            self::assertStringContainsString('workerId=1', (string) file_get_contents($dir.'/timer-ticks.log'), '心跳来自 task worker (workerId=1)');
        } finally {
            $this->stopServer($fixture);
        }
    }

    public function testFileDriverFallbackWhenSwooleTaskWorkerDisabled(): void
    {
        // 二期驱动选择：swoole 模式 + SWOOLE_TASK_WORKER_NUM 未设置时
        // 文件驱动兜底接管 QueueInterface（投递写文件，由 task-worker
        // 命令消费；swoole 驱动零介入——server 不开 task worker）
        $port = TaskE2ePorts::port(self::OFFSET_TASK_DISABLED);
        $fixture = $this->startServer($port, false);
        $dir = $fixture['dir'];

        try {
            $response = $this->http($port, 'GET', '/ping');
            self::assertSame(200, $response['status'], 'SWOOLE_TASK_WORKER_NUM 未设置时 HTTP 正常服务');

            $capability = $this->http($port, 'GET', '/task-capability');
            self::assertSame(200, $capability['status']);
            self::assertSame(
                ['taskQueue' => 'file'],
                json_decode($capability['body'], true),
                '未启用 task worker 时文件驱动兜底'
            );

            // HTTP 侧投递即写队列文件（立即返回，异步消费）
            $put = $this->http($port, 'POST', '/task');
            self::assertSame(200, $put['status']);
            self::assertFileExists(
                $dir.'/runtime/task-queue/queue.txt',
                '文件驱动投递落队列文件（默认 {base_path}/runtime/task-queue）'
            );
        } finally {
            $this->stopServer($fixture);
        }
    }

    /**
     * 构建 fixture 项目并启动 swoole server 子进程.
     *
     * @return array{proc: resource, dir: string}
     */
    private function startServer(int $port, bool $taskEnabled): array
    {
        // 端口占用前置检查：直接给出可读提示（含换端口方法），免得等 15s 超时
        if (null !== ($reason = TaskE2ePorts::unavailableReason(self::HOST, $port))) {
            $this->fail($reason);
        }

        // vendor 目录由 composer 自动加载器给出，monorepo 与拆包仓布局通用
        $vendorDir = TaskE2eVendorDir::resolve();
        $dir = sys_get_temp_dir().'/kuiper-task-e2e-'.($taskEnabled ? 'enabled' : 'disabled').'-'.getmypid();
        $this->removeDir($dir);
        foreach (['public', 'src', 'vendor', 'logs'] as $sub) {
            mkdir($dir.'/'.$sub, 0777, true);
        }
        $this->copyDir(__DIR__.'/fixture', $dir);

        file_put_contents($dir.'/composer.json', (string) json_encode([
            'name' => 'kuiper/task-e2e-fixture',
            'extra' => [
                'runtime' => ['class' => 'kuiper\\runtime\\Runtime'],
                'kuiper' => ['config-file' => 'src/container.php'],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        // 转发到仓库 autoloader，并补 fixture 类的 psr-4 映射：
        // kuiper Runtime::createContainer() 会 require project_dir 下的
        // vendor/autoload.php，fixture 的 E2eTask 命名空间经此注册
        // （psr-4 前缀被剥掉，映射目录须指到 src/E2eTask 一层）
        file_put_contents($dir.'/vendor/autoload.php', sprintf(
            "<?php\n\n\$loader = require %s;\n\$loader->addPsr4('E2eTask\\\\', %s);\n\nreturn \$loader;\n",
            var_export($vendorDir.'/autoload.php', true),
            var_export($dir.'/src/E2eTask', true)
        ));
        // 引导模板：固定 kuiper Runtime 与 project_dir（复用仓库模板会用
        // 仓库自身位置算 project_dir，fixture 的 component_scan 全部失效）
        file_put_contents($dir.'/vendor/autoload_runtime.php', sprintf(
            "<?php\n\n\$_SERVER['APP_RUNTIME'] ??= \$_ENV['APP_RUNTIME'] ?? 'kuiper\\\\runtime\\\\Runtime';\n\$_SERVER['APP_RUNTIME_OPTIONS'] ??= \$_ENV['APP_RUNTIME_OPTIONS'] ?? [];\n\$_SERVER['APP_RUNTIME_OPTIONS'] = array_merge(\$_SERVER['APP_RUNTIME_OPTIONS'], ['project_dir' => %s]);\n\nreturn require %s;\n",
            var_export($dir, true),
            var_export($vendorDir.'/autoload_runtime.php', true)
        ));
        touch($dir.'/logs/.gitkeep');

        $env = [
            'PATH' => $_SERVER['PATH'] ?? getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'HOME' => $_SERVER['HOME'] ?? getenv('HOME') ?: sys_get_temp_dir(),
            'SERVER_MODE' => 'swoole',
            'SWOOLE_HOST' => self::HOST,
            'SWOOLE_PORT' => (string) $port,
            'SWOOLE_WORKER_NUM' => '1',
            'SWOOLE_LOG_LEVEL' => '4',
            'E2E_TASK_DIR' => $dir,
            'LOGGING_PATH' => $dir.'/logs',
        ];
        if ($taskEnabled) {
            $env['SWOOLE_TASK_WORKER_NUM'] = '1';
        }

        $proc = proc_open(
            ['php', 'public/index.php'],
            [
                1 => ['file', $dir.'/server-stdout.log', 'w'],
                2 => ['file', $dir.'/server-stderr.log', 'w'],
            ],
            $pipes,
            $dir,
            $env
        );
        if (!\is_resource($proc)) {
            $this->fail('无法启动 swoole server 进程');
        }

        $probe = $this->pollFor(fn (): ?bool => 200 === $this->http($port, 'GET', '/ping')['status'] ? true : null, 15.0);
        if (true !== $probe) {
            $output = $this->dumpServerOutput($dir);
            proc_terminate($proc);
            proc_close($proc);
            $this->fail("server 未在 15s 内就绪（port $port）：".$output.TaskE2ePorts::bindFailureHint($output));
        }

        return $this->servers[] = ['proc' => $proc, 'dir' => $dir];
    }

    private function stopServer(array $server): void
    {
        proc_terminate($server['proc']);
        proc_close($server['proc']);
        $this->removeDir($server['dir']);
        $this->servers = array_values(array_filter(
            $this->servers,
            static fn (array $s): bool => $s['dir'] !== $server['dir']
        ));
    }

    /**
     * @return array{status: int, body: string}
     */
    private function http(int $port, string $method, string $path): array
    {
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => "Content-Type: application/json\r\n",
            'content' => 'POST' === $method ? '{}' : '',
            'ignore_errors' => true,
            'timeout' => 3,
        ]]);
        $body = @file_get_contents(sprintf('http://%s:%d%s', self::HOST, $port, $path), false, $context);
        $status = 0;
        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $header, $m)) {
                $status = (int) $m[1];
                break;
            }
        }

        return ['status' => $status, 'body' => false === $body ? '' : $body];
    }

    /**
     * 轮询直到回调返回非 null 或超时.
     *
     * @template T
     *
     * @param callable(): (?T) $probe
     *
     * @return T|null
     */
    private function pollFor(callable $probe, float $timeoutSeconds): mixed
    {
        $deadline = microtime(true) + $timeoutSeconds;
        while (microtime(true) < $deadline) {
            $result = $probe();
            if (null !== $result) {
                return $result;
            }
            usleep(100_000);
        }

        return null;
    }

    private function dumpServerOutput(string $dir): string
    {
        $parts = [];
        foreach (['server-stderr.log', 'server-stdout.log'] as $file) {
            if (\file_exists($dir.'/'.$file)) {
                $parts[] = "=== $file ===\n".substr((string) file_get_contents($dir.'/'.$file), -2000);
            }
        }

        return implode("\n", $parts) ?: '(无 server 输出)';
    }

    private function removeDir(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    private function copyDir(string $source, string $target): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($items as $item) {
            $path = $target.'/'.$items->getSubPathName();
            $item->isDir() ? @mkdir($path, 0777, true) : @copy($item->getPathname(), $path);
        }
    }
}
