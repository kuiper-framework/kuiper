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
 * beanstalkd 驱动端到端：HTTP 侧多端点故障转移投递（主端点不可达时
 * 切换候选）→ `task-worker-pool` 多进程编排消费（master fork worker）
 * → SIGTERM 池级优雅退出.
 *
 * 需要本机 beanstalkd（127.0.0.1:11300）与 ext-pcntl，不可用整类 skip.
 */
class BeanstalkPoolE2eTest extends TestCase
{
    private const HOST = '127.0.0.1';

    private const PORT_BEANSTALK = 11300;

    private const PORT_DEAD = 19999;

    /** 端口 = KUIPER_TASK_E2E_PORT_BASE（默认 18193）+ 4 */
    private const OFFSET_HTTP = 4;

    /**
     * @var list<array{proc: resource, dir: string, name: string}>
     */
    private array $processes = [];

    protected function setUp(): void
    {
        $conn = @fsockopen(self::HOST, self::PORT_BEANSTALK, $errno, $errstr, 1);
        if (false === $conn) {
            $this->markTestSkipped("beanstalkd 不可用（".self::HOST.':'.self::PORT_BEANSTALK."）：$errstr");
        }
        fclose($conn);
        if (!\function_exists('pcntl_fork')) {
            $this->markTestSkipped('需要 ext-pcntl 验证消费池');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            proc_terminate($process['proc']);
            @proc_close($process['proc']);
        }
        $this->processes = [];
    }

    public function testHttpSubmitWithEndpointFailoverAndPoolConsume(): void
    {
        $dir = $this->createFixtureDir('beanstalk-pool');
        $port = TaskE2ePorts::port(self::OFFSET_HTTP);
        // 端口占用前置检查：直接给出可读提示（含换端口方法），免得等 15s 超时
        if (null !== ($reason = TaskE2ePorts::unavailableReason(self::HOST, $port))) {
            $this->fail($reason);
        }

        // 1. php -S 起 HTTP 服务：主端点指向不可达端口（19999）、候选列表
        //    含真实实例——投递端 put 走多端点故障转移
        $server = $this->spawn($dir, 'server', ['php', '-S', self::HOST.':'.$port, 'public/index.php'], [
            'SERVER_MODE' => 'php',
            'TASK_DRIVER' => 'beanstalkd',
            'TASK_BEANSTALK_HOST' => self::HOST,
            'TASK_BEANSTALK_PORT' => (string) self::PORT_DEAD,
            'TASK_BEANSTALK_ENDPOINTS' => self::HOST.':'.self::PORT_DEAD.','.self::HOST.':'.self::PORT_BEANSTALK,
        ]);
        $probe = $this->pollFor(fn (): ?bool => 200 === $this->http($port, 'GET', '/ping')['status'] ? true : null, 15.0);
        if (true !== $probe) {
            $output = $this->dumpProcessOutput($dir);
            $this->fail('php -S server 未就绪：'.$output.TaskE2ePorts::bindFailureHint($output));
        }

        // 2. task-worker-pool 消费池（静态好端点单槽位：坏端点槽位会触发
        //    短命崩溃自愈退出，与投递端故障转移分开设点）
        $pool = $this->spawn($dir, 'task-worker-pool', ['php', 'bin/console', 'task-worker-pool'], [
            'SERVER_MODE' => 'php',
            'TASK_DRIVER' => 'beanstalkd',
            'TASK_BEANSTALK_HOST' => self::HOST,
            'TASK_BEANSTALK_PORT' => (string) self::PORT_BEANSTALK,
            'TASK_POOL_TUBES' => 'default=1',
            'TASK_POOL_HEALTH_FILE' => $dir.'/pool-health',
            'TASK_POOL_PID_PATH' => $dir,
            'TASK_POOL_SLEEP_INTERVAL' => '1',
            'TASK_POOL_DRAIN_TIMEOUT' => '5',
        ]);
        $this->pollFor(function () use ($dir): ?bool {
            $output = (string) @file_get_contents($dir.'/task-worker-pool-stderr.log');

            return str_contains($output, 'start task consumer pool') ? true : null;
        }, 15.0);

        // 3. HTTP 侧投递：put 先试坏端点（连接失败进冷却）再切真实实例
        $response = $this->http($port, 'POST', '/task');
        self::assertSame(200, $response['status'], '多端点故障转移投递成功');
        $body = json_decode($response['body'], true);
        self::assertSame('beanstalkd', $body['driver'] ?? null, 'beanstalkd 驱动投递');

        // 4. 池 worker 消费（处理器落结果文件，含 traceContext 槽位读取）
        $result = $this->pollFor(static fn (): ?array => \file_exists($dir.'/task-result.json')
            ? json_decode((string) file_get_contents($dir.'/task-result.json'), true)
            : null, 20.0);
        self::assertNotNull($result, '池 worker 未消费任务，输出: '.$this->dumpProcessOutput($dir));
        self::assertSame('hello-from-http', $result['message'], '任务对象跨进程送达消费池 worker');
        self::assertArrayHasKey('traceContext', $result, '任务对象 traceContext 槽位跨进程可达（未启用 otel 时为 null）');

        // 5. SIGTERM 池级优雅退出：master 转发给 worker、drain 后退出码 0
        proc_terminate($pool['proc'], SIGTERM);
        $deadline = microtime(true) + 15.0;
        do {
            usleep(100_000);
            $status = proc_get_status($pool['proc']);
            if (!$status['running']) {
                break;
            }
        } while (microtime(true) < $deadline);
        self::assertFalse($status['running'] ?? true, 'SIGTERM 后池 master 退出');
        proc_close($pool['proc']);
        $this->processes = array_values(array_filter($this->processes, static fn (array $p): bool => 'task-worker-pool' !== $p['name'] || $p['dir'] !== $dir));
        self::assertStringContainsString('task consumer pool stopped gracefully', (string) @file_get_contents($dir.'/task-worker-pool-stdout.log'), '池优雅退出路径');

        proc_terminate($server['proc']);
        proc_close($server['proc']);
        $this->processes = array_values(array_filter($this->processes, static fn (array $p): bool => $p['dir'] !== $dir));
    }

    /**
     * 构建 fixture 项目目录（复用仓库 autoloader + 注入 fixture psr-4）.
     */
    private function createFixtureDir(string $label): string
    {
        // vendor 目录由 composer 自动加载器给出，monorepo 与拆包仓布局通用
        $vendorDir = TaskE2eVendorDir::resolve();
        $dir = sys_get_temp_dir().'/kuiper-task-beanstalk-e2e-'.$label.'-'.getmypid();
        $this->removeDir($dir);
        foreach (['public', 'bin', 'src', 'vendor', 'logs'] as $sub) {
            mkdir($dir.'/'.$sub, 0777, true);
        }
        $this->copyDir(__DIR__.'/fixture-process', $dir);

        file_put_contents($dir.'/composer.json', (string) json_encode([
            'name' => 'kuiper/task-beanstalk-e2e-fixture',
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
     * @param list<string>              $command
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
            'timeout' => 10,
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
        foreach (['server-stdout.log', 'server-stderr.log', 'task-worker-pool-stdout.log', 'task-worker-pool-stderr.log'] as $file) {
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
