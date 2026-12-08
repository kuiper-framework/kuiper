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
 * 进程文件驱动端到端：HTTP 侧投递写队列文件，`console task-worker`
 * 常驻命令消费执行处理器（真实子进程，落结果文件断言）.
 *
 * 场景一（php 模式）：SERVER_MODE=php 用 php -S 起 HTTP 服务，
 *   task-worker 命令独立进程消费；SIGTERM 优雅退出（退出码 0）.
 *
 * 场景二（swoole 模式 + SWOOLE_TASK_WORKER_NUM=0）：文件驱动兜底——
 *   swoole server 不开 task worker，投递走队列文件，由同一命令消费.
 */
class ProcessTaskE2eTest extends TestCase
{
    private const HOST = '127.0.0.1';

    /** 端口 = KUIPER_TASK_E2E_PORT_BASE（默认 18193）+ 2 */
    private const OFFSET_PHP = 2;

    /** 端口 = KUIPER_TASK_E2E_PORT_BASE（默认 18193）+ 3 */
    private const OFFSET_SWOOLE = 3;

    /**
     * @var list<array{proc: resource, dir: string, name: string}>
     */
    private array $processes = [];

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            proc_terminate($process['proc']);
            @proc_close($process['proc']);
        }
        $this->processes = [];
    }

    public function testPhpModeHttpSubmitAndCommandConsume(): void
    {
        if (!\function_exists('pcntl_signal')) {
            $this->markTestSkipped('需要 ext-pcntl 验证优雅退出');
        }
        $dir = $this->createFixtureDir('php');
        $port = TaskE2ePorts::port(self::OFFSET_PHP);
        // 端口占用前置检查：直接给出可读提示（含换端口方法），免得等 15s 超时
        if (null !== ($reason = TaskE2ePorts::unavailableReason(self::HOST, $port))) {
            $this->fail($reason);
        }

        // 1. php -S 起 HTTP 服务（Psr15Runner）
        $server = $this->spawn($dir, 'server', ['php', '-S', self::HOST.':'.$port, 'public/index.php'], ['SERVER_MODE' => 'php']);
        $probe = $this->pollFor(fn (): ?bool => 200 === $this->http($port, 'GET', '/ping')['status'] ? true : null, 15.0);
        if (true !== $probe) {
            $output = $this->dumpProcessOutput($dir);
            $this->fail('php -S server 未就绪：'.$output.TaskE2ePorts::bindFailureHint($output));
        }

        // 2. task-worker 命令常驻消费进程（文件驱动）
        $worker = $this->spawn($dir, 'task-worker', ['php', 'bin/console', 'task-worker'], ['SERVER_MODE' => 'php']);
        $this->pollFor(function () use ($dir): ?bool {
            $output = (string) @file_get_contents($dir.'/task-worker-stderr.log');
            if (str_contains($output, 'consumed')) {
                return true;
            }
            self::assertStringNotContainsString('PHP Fatal', (string) @file_get_contents($dir.'/task-worker-stdout.log'));

            return null;
        }, 10.0);

        // 3. HTTP 侧投递（put 即写文件立即返回）
        $response = $this->http($port, 'POST', '/task');
        self::assertSame(200, $response['status'], '投递接口返回 200');
        $body = json_decode($response['body'], true);
        self::assertSame('file', $body['driver'] ?? null, 'php 模式走文件驱动');

        // 4. task-worker 命令进程消费（处理器落结果文件）
        $result = $this->pollFor(static fn (): ?array => \file_exists($dir.'/task-result.json')
            ? json_decode((string) file_get_contents($dir.'/task-result.json'), true)
            : null, 15.0);
        self::assertNotNull($result, 'task-worker 未消费任务，输出: '.$this->dumpProcessOutput($dir));
        self::assertSame('hello-from-http', $result['message'], '任务对象跨进程送达');
        self::assertSame(0, $result['fromWorkerId'], '文件驱动 fromWorkerId 固定 0');

        // 5. SIGTERM 优雅退出：当前批次处理完、退出码 0
        proc_terminate($worker['proc'], SIGTERM);
        // 等命令自行退出（处理完循环再返回 SUCCESS）
        $deadline = microtime(true) + 10.0;
        do {
            usleep(100_000);
            $status = proc_get_status($worker['proc']);
            if (!$status['running']) {
                break;
            }
        } while (microtime(true) < $deadline);
        self::assertFalse($status['running'] ?? true, 'SIGTERM 后命令退出');
        proc_close($worker['proc']);
        $this->processes = array_values(array_filter($this->processes, static fn (array $p): bool => 'task-worker' !== $p['name'] || $p['dir'] !== $dir));
        self::assertStringContainsString('stopped gracefully', (string) @file_get_contents($dir.'/task-worker-stdout.log'), '优雅退出路径');

        proc_terminate($server['proc']);
        proc_close($server['proc']);
        $this->processes = array_values(array_filter($this->processes, static fn (array $p): bool => $p['dir'] !== $dir));
    }

    public function testSwooleModeFileDriverFallbackWithCommand(): void
    {
        if (!\extension_loaded('swoole')) {
            $this->markTestSkipped('需要 ext-swoole 扩展');
        }
        $dir = $this->createFixtureDir('swoole');
        $port = TaskE2ePorts::port(self::OFFSET_SWOOLE);
        // 端口占用前置检查：直接给出可读提示（含换端口方法），免得等 15s 超时
        if (null !== ($reason = TaskE2ePorts::unavailableReason(self::HOST, $port))) {
            $this->fail($reason);
        }

        // swoole HTTP server（SWOOLE_TASK_WORKER_NUM 未设置 → 文件驱动兜底）
        $server = $this->spawn($dir, 'server', ['php', 'public/index.php'], [
            'SERVER_MODE' => 'swoole',
            'SWOOLE_HOST' => self::HOST,
            'SWOOLE_PORT' => (string) $port,
            'SWOOLE_WORKER_NUM' => '1',
            'SWOOLE_LOG_LEVEL' => '4',
        ]);
        $probe = $this->pollFor(fn (): ?bool => 200 === $this->http($port, 'GET', '/ping')['status'] ? true : null, 15.0);
        if (true !== $probe) {
            $output = $this->dumpProcessOutput($dir);
            $this->fail('swoole server 未就绪：'.$output.TaskE2ePorts::bindFailureHint($output));
        }
        $capability = $this->http($port, 'GET', '/task-capability');
        self::assertSame(
            ['taskQueue' => 'file'],
            json_decode($capability['body'], true),
            'swoole 模式未启用 task worker 时文件驱动兜底'
        );

        // task-worker 命令消费进程与 swoole HTTP server 共享队列目录
        $worker = $this->spawn($dir, 'task-worker', ['php', 'bin/console', 'task-worker'], ['SERVER_MODE' => 'swoole']);
        $this->pollFor(function () use ($dir): ?bool {
            $output = (string) @file_get_contents($dir.'/task-worker-stderr.log');

            return str_contains($output, 'consumed') ? true : null;
        }, 10.0);

        $response = $this->http($port, 'POST', '/task');
        self::assertSame(200, $response['status']);

        $result = $this->pollFor(static fn (): ?array => \file_exists($dir.'/task-result.json')
            ? json_decode((string) file_get_contents($dir.'/task-result.json'), true)
            : null, 15.0);
        self::assertNotNull($result, 'task-worker 未消费任务，输出: '.$this->dumpProcessOutput($dir));
        self::assertSame('hello-from-http', $result['message']);
    }

    /**
     * 构建 fixture 项目目录（复用仓库 autoloader + 注入 fixture psr-4）.
     */
    private function createFixtureDir(string $label): string
    {
        // vendor 目录由 composer 自动加载器给出，monorepo 与拆包仓布局通用
        $vendorDir = TaskE2eVendorDir::resolve();
        $dir = sys_get_temp_dir().'/kuiper-task-process-e2e-'.$label.'-'.getmypid();
        $this->removeDir($dir);
        foreach (['public', 'bin', 'src', 'vendor', 'logs'] as $sub) {
            mkdir($dir.'/'.$sub, 0777, true);
        }
        $this->copyDir(__DIR__.'/fixture-process', $dir);

        file_put_contents($dir.'/composer.json', (string) json_encode([
            'name' => 'kuiper/task-process-e2e-fixture',
            'extra' => [
                'runtime' => ['class' => 'kuiper\\runtime\\Runtime'],
                'kuiper' => ['config-file' => 'src/container.php'],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        // 转发到仓库 autoloader，并补 fixture 类的 psr-4 映射
        file_put_contents($dir.'/vendor/autoload.php', sprintf(
            "<?php\n\n\$loader = require %s;\n\$loader->addPsr4('E2eProcess\\\\', %s);\n\nreturn \$loader;\n",
            var_export($vendorDir.'/autoload.php', true),
            var_export($dir.'/src/E2eProcess', true)
        ));
        // 引导模板：固定 kuiper Runtime 与 project_dir
        file_put_contents($dir.'/vendor/autoload_runtime.php', sprintf(
            "<?php\n\n\$_SERVER['APP_RUNTIME'] ??= \$_ENV['APP_RUNTIME'] ?? 'kuiper\\\\runtime\\\\Runtime';\n\$_SERVER['APP_RUNTIME_OPTIONS'] ??= \$_ENV['APP_RUNTIME_OPTIONS'] ?? [];\n\$_SERVER['APP_RUNTIME_OPTIONS'] = array_merge(\$_SERVER['APP_RUNTIME_OPTIONS'], ['project_dir' => %s]);\n\nreturn require %s;\n",
            var_export($dir, true),
            var_export($vendorDir.'/autoload_runtime.php', true)
        ));
        touch($dir.'/logs/.gitkeep');

        return $dir;
    }

    /**
     * 启动子进程（共享 fixture 环境变量）.
     *
     * @param list<string>       $command
     * @param array<string, int|string> $extraEnv
     */
    private function spawn(string $dir, string $name, array $command, array $extraEnv = []): array
    {
        $env = array_merge([
            'PATH' => $_SERVER['PATH'] ?? getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'HOME' => $_SERVER['HOME'] ?? getenv('HOME') ?: sys_get_temp_dir(),
            'E2E_TASK_DIR' => $dir,
            'LOGGING_PATH' => $dir.'/logs',
            'SWOOLE_LOG_LEVEL' => '4',
            'TASK_POLL_INTERVAL' => '1',
        ], $extraEnv);

        $proc = proc_open(
            $command,
            [
                1 => ['file', $dir.'/'.$name.'-stdout.log', 'w'],
                2 => ['file', $dir.'/'.$name.'-stderr.log', 'w'],
            ],
            $pipes,
            $dir,
            $env
        );
        if (!\is_resource($proc)) {
            $this->fail("无法启动 $name 进程");
        }

        return $this->processes[] = ['proc' => $proc, 'dir' => $dir, 'name' => $name];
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

    private function dumpProcessOutput(string $dir): string
    {
        $parts = [];
        foreach (['server-stdout.log', 'server-stderr.log', 'task-worker-stdout.log', 'task-worker-stderr.log'] as $file) {
            if (\file_exists($dir.'/'.$file)) {
                $parts[] = "=== $file ===\n".substr((string) file_get_contents($dir.'/'.$file), -2000);
            }
        }

        return implode("\n", $parts) ?: '(无进程输出)';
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
