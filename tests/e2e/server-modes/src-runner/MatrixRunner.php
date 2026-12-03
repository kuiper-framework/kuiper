<?php

declare(strict_types=1);

namespace KuiperE2e\Runner;

/**
 * 服务器形态端到端矩阵（见 run.php 顶部说明）.
 *
 * @phpstan-type ProbeResponse array{status: int, body: string, headers: array<string, string>}
 * @phpstan-type Expectation array{
 *     status: int,
 *     json?: array<mixed>|null,
 *     text?: string|null,
 *     contains?: string|null,
 *     content_type?: string|null,
 *     header?: array{0: string, 1: string}|null,
 *     header_absent?: string|null,
 * }
 * @phpstan-type CaseResult array{id: string, pass: bool, detail: string}
 */
final class MatrixRunner
{
    private const MODES = ['php', 'swoole', 'frankenphp'];

    /** @var string|null frankenphp 二进制路径（运行时探测） */
    private static ?string $frankenPhpBin = null;

    public static function main(array $argv): int
    {
        $options = self::parseArgs($argv);
        $repoRoot = dirname(__DIR__, 4);
        $runtimeAutoload = $repoRoot.'/vendor/autoload_runtime.php';
        if (!is_file($repoRoot.'/vendor/autoload.php') || !is_file($runtimeAutoload)) {
            fwrite(STDERR, "错误：先在仓库根执行 composer install（缺 vendor/autoload_runtime.php）\n");

            return 2;
        }

        $modes = $options['modes'];
        if (\in_array('frankenphp', $modes, true) && !self::findFrankenPhp()) {
            fwrite(STDERR, "frankenphp 不在 PATH，跳过 frankenphp 形态（CI 需安装后重跑）\n");
            $modes = array_values(array_diff($modes, ['frankenphp']));
        }

        $basePort = $options['base-port'];
        $ports = [
            'php' => $basePort,
            'swoole' => $basePort + 1,
            'frankenphp' => $basePort + 2,
        ];
        foreach ($modes as $mode) {
            if (HttpProbe::portInUse($ports[$mode])) {
                fwrite(STDERR, sprintf("错误：端口 %d 已被占用，请用 --base-port 换一个端口段\n", $ports[$mode]));

                return 2;
            }
        }

        echo "kuiper 服务器形态端到端矩阵\n";
        echo "  仓库根: $repoRoot\n";
        echo '  形态:   '.implode(', ', $modes)."\n\n";

        /** @var array<string, array<string, ProbeResponse>> $snapshots mode => caseId => response */
        $snapshots = [];
        /** @var array<string, array<string, CaseResult>> $results mode => caseId => result */
        $results = [];
        $servers = [];

        try {
            foreach ($modes as $mode) {
                echo "== 形态 $mode (port {$ports[$mode]}) ==\n";
                $project = self::buildProject($repoRoot, $runtimeAutoload, $mode, $ports[$mode]);
                $server = self::startServer($mode, $project, $ports[$mode]);
                $servers[$mode] = [$server, $project];

                if (!HttpProbe::waitReady("http://127.0.0.1:{$ports[$mode]}/healthz")) {
                    echo self::dumpProcessOutput($server);
                    echo sprintf("  服务器未就绪（stderr 已见上；临时目录 %s）\n", $project['dir']);
                    $results[$mode] = self::allFailed('服务器未就绪');
                    $snapshots[$mode] = [];
                    if ($options['keep']) {
                        continue;
                    }

                    return self::report($modes, $results, $snapshots);
                }

                [$results[$mode], $snapshots[$mode]] = self::runAssertions($ports[$mode], $project['dir']);
                foreach ($results[$mode] as $caseId => $result) {
                    echo sprintf("  [%s] %s %s\n", $result['pass'] ? '✓' : '✗', $caseId, $result['pass'] ? '' : '—— '.$result['detail']);
                }
                echo "\n";
            }

            return self::report($modes, $results, $snapshots);
        } finally {
            if (!$options['keep']) {
                self::stopAll($servers);
            } else {
                echo '--keep：进程与临时目录保留（端口 '.implode('/', array_map(
                    static fn (string $m): int => $ports[$m],
                    array_keys($servers)
                )).")，自行排查后请清理\n";
            }
        }
    }

    /**
     * @return array{modes: list<string>, 'base-port': int, keep: bool}
     */
    private static function parseArgs(array $argv): array
    {
        $modes = self::MODES;
        $basePort = 18091;
        $keep = false;
        foreach (\array_slice($argv, 1) as $arg) {
            if (preg_match('/^--modes=([\w,]+)$/', $arg, $m)) {
                $requested = array_map('trim', explode(',', strtolower($m[1])));
                $unknown = array_diff($requested, self::MODES);
                if ($unknown) {
                    fwrite(STDERR, '未知形态：'.implode(',', $unknown).'（可选 '.implode(',', self::MODES)."）\n");
                    exit(2);
                }
                $modes = array_values(array_intersect(self::MODES, $requested));

                continue;
            }
            if (preg_match('/^--base-port=(\d+)$/', $arg, $m)) {
                $basePort = (int) $m[1];

                continue;
            }
            if ('--keep' === $arg) {
                $keep = true;

                continue;
            }
            if ('--verbose' === $arg) {
                continue;
            }
            fwrite(STDERR, "未知参数 $arg\n");
            exit(2);
        }

        return ['modes' => $modes, 'base-port' => $basePort, 'keep' => $keep];
    }

    /**
     * 生成临时 fixture 项目：app/ 拷贝 + 转发 autoloader（附 psr-4）+ Caddyfile.
     *
     * @return array{dir: string, caddyfile: string}
     */
    private static function buildProject(string $repoRoot, string $runtimeAutoload, string $mode, int $port): array
    {
        $dir = sys_get_temp_dir().'/kuiper-e2e-server-modes-'.$mode.'-'.getmypid();
        self::removeDir($dir);
        foreach (['public', 'src', 'vendor', 'logs'] as $sub) {
            mkdir($dir.'/'.$sub, 0777, true);
        }
        self::copyDir(dirname(__DIR__).'/app', $dir);

        file_put_contents($dir.'/composer.json', (string) json_encode([
            'name' => 'kuiper/e2e-server-modes-fixture',
            'extra' => [
                // 真实 kuiper 应用的标准声明：symfony/runtime 插件据此把
                // vendor/autoload_runtime.php 的默认 Runtime 换成 kuiper 增强版
                // （dotenv 静默跳过、SERVER_MODE 分派等全在 kuiper Runtime 里）
                'runtime' => ['class' => 'kuiper\runtime\Runtime'],
                'kuiper' => ['config-file' => 'src/container.php'],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        // 转发到 kuiper 仓的 autoloader，并补上 fixture 类的 psr-4 映射
        file_put_contents($dir.'/vendor/autoload.php', sprintf(
            "<?php\n\n\$loader = require %s;\n\$loader->addPsr4('KuiperE2e\\\\', %s);\n\nreturn \$loader;\n",
            var_export($repoRoot.'/vendor/autoload.php', true),
            var_export($dir.'/src', true)
        ));
        // 生成版 autoload_runtime：先固定 Runtime 类与 project_dir（必须指向
        // 临时项目根——仓库 vendor 里的引导模板会用自身位置算 project_dir，
        // 复用它会让容器去读 kuiper 仓库的 composer.json，fixture 的
        // component_scan 全部失效）；模板内的 `+=` 保留已设置的键
        file_put_contents($dir.'/vendor/autoload_runtime.php', sprintf(
            "<?php\n\n// e2e fixture 运行时引导：Runtime 固定为 kuiper\\runtime\\Runtime，\n// project_dir 指向 fixture 项目根\n\$_SERVER['APP_RUNTIME'] ??= \$_ENV['APP_RUNTIME'] ?? 'kuiper\\\\runtime\\\\Runtime';\n\$_SERVER['APP_RUNTIME_OPTIONS'] ??= \$_ENV['APP_RUNTIME_OPTIONS'] ?? [];\n\$_SERVER['APP_RUNTIME_OPTIONS'] = array_merge(\$_SERVER['APP_RUNTIME_OPTIONS'], ['project_dir' => %s]);\n\nreturn require %s;\n",
            var_export($dir, true),
            var_export($runtimeAutoload, true)
        ));
        touch($dir.'/logs/.gitkeep');

        $caddyfile = '';
        if ('frankenphp' === $mode) {
            $caddyfile = $dir.'/Caddyfile';
            file_put_contents($caddyfile, str_replace(
                ['__E2E_PROJECT_DIR__', '__E2E_PORT__'],
                [$dir, (string) $port],
                (string) file_get_contents(dirname(__DIR__).'/Caddyfile.template')
            ));
        }

        return ['dir' => $dir, 'caddyfile' => $caddyfile];
    }

    /**
     * 按形态起服务器进程（后台）.
     *
     * @param array{dir: string, caddyfile: string} $project
     *
     * @return array{proc: resource, pipes: array<mixed>, stderr: string}
     */
    private static function startServer(string $mode, array $project, int $port): array
    {
        // 子进程环境用白名单：PATH/HOME 供 shell 探测与 caddy 缓存，
        // 其余按形态注入，避免继承父进程全部 $_SERVER/$_ENV 造成形态间互相污染
        $env = [
            'PATH' => $_SERVER['PATH'] ?? getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'HOME' => $_SERVER['HOME'] ?? getenv('HOME') ?: sys_get_temp_dir(),
            'LOGGING_PATH' => $project['dir'].'/logs',
        ];
        switch ($mode) {
            case 'php':
                $cmd = ['php', '-S', '127.0.0.1:'.$port, '-t', 'public', 'public/index.php'];
                break;
            case 'swoole':
                $cmd = ['php', 'public/index.php'];
                $env += [
                    'SERVER_MODE' => 'swoole',
                    'SWOOLE_HOST' => '127.0.0.1',
                    'SWOOLE_PORT' => (string) $port,
                    'SWOOLE_WORKER_NUM' => '1',
                ];
                break;
            case 'frankenphp':
                $cmd = [self::$frankenPhpBin ?? 'frankenphp', 'run', '--config', $project['caddyfile']];
                // caddy 的数据/配置/缓存目录隔离到临时项目内，不污染本机
                $env += [
                    'PORT' => (string) $port,
                    'XDG_DATA_HOME' => $project['dir'].'/.caddy/data',
                    'XDG_CONFIG_HOME' => $project['dir'].'/.caddy/config',
                    'XDG_CACHE_HOME' => $project['dir'].'/.caddy/cache',
                ];
                foreach (['data', 'config', 'cache'] as $sub) {
                    mkdir($project['dir'].'/.caddy/'.$sub, 0777, true);
                }
                break;
            default:
                throw new \InvalidArgumentException("未知形态 $mode");
        }

        $stderrFile = $project['dir'].'/server-stderr.log';
        $proc = proc_open(
            $cmd,
            [1 => ['file', $project['dir'].'/server-stdout.log', 'w'], 2 => ['file', $stderrFile, 'w']],
            $pipes,
            $project['dir'],
            $env
        );
        if (!\is_resource($proc)) {
            throw new \RuntimeException('无法启动进程：'.implode(' ', $cmd));
        }

        return ['proc' => $proc, 'pipes' => $pipes, 'stderr' => $stderrFile];
    }

    /**
     * 对一个形态执行完整断言套件.
     *
     * @return array{0: array<string, CaseResult>, 1: array<string, ProbeResponse>}
     */
    private static function runAssertions(int $port, string $projectDir): array
    {
        $base = "http://127.0.0.1:$port";
        $results = [];
        $snapshots = [];

        $rpcBody = '{"jsonrpc":"2.0","id":1,"method":"e2e.MathService.add","params":{"a":1,"b":2}}';
        $cases = [
            'echo-json(普通JSON路由)' => ['GET', '/api/echo?name=kuiper', null, [
                'status' => 200, 'json' => ['echo' => 'kuiper'], 'content_type' => 'application/json', 'header_absent' => 'x-e2e-tag',
            ]],
            'not-found(404路径)' => ['GET', '/api/missing', null, ['status' => 404]],
            'exception(异常路由500)' => ['GET', '/api/boom', null, ['status' => 500]],
            'health-route(显式健康检查)' => ['GET', '/health', null, ['status' => 200, 'json' => ['status' => 'up']]],
            'health-mw(HealthyStatus中间件)' => ['GET', '/healthz', null, ['status' => 200, 'text' => 'ok']],
            'middleware-get(GET中间件路由)' => ['GET', '/api/admin', null, [
                'status' => 200, 'json' => ['admin' => true], 'header' => ['x-e2e-tag', 'tagged-by-middleware'],
            ]],
            'middleware-post(POST中间件路由)' => ['POST', '/api/admin', 'ignored=1', [
                'status' => 200, 'json' => ['submitted' => true], 'header' => ['x-e2e-tag', 'tagged-by-middleware'],
            ]],
            'rpc-add(POST /rpc 回归断言)' => ['POST', '/rpc', $rpcBody, [
                'status' => 200,
                'json' => ['jsonrpc' => '2.0', 'id' => 1, 'result' => 3],
                'content_type' => 'application/json',
            ]],
        ];

        foreach ($cases as $caseId => [$method, $path, $body, $expect]) {
            $headers = [];
            if (null !== $body && str_starts_with($body, '{')) {
                $headers['Content-Type'] = 'application/json';
            }
            $response = HttpProbe::request($method, $base.$path, $headers, $body ?? '');
            $snapshots[(string) $caseId] = $response;
            $results[(string) $caseId] = self::check($caseId, $expect, $response);
        }

        // access log 断言：/api/echo 请求应已记录（AccessLog 由 WebConfiguration 默认挂载）
        $accessLog = $projectDir.'/logs/access.log';
        $logged = is_file($accessLog) && str_contains((string) file_get_contents($accessLog), '/api/echo');
        $results['access-log(AccessLog 记录)'] = [
            'id' => 'access-log',
            'pass' => $logged,
            'detail' => $logged ? '' : sprintf('logs/access.log 未包含 /api/echo 记录（文件存在: %s）', var_export(is_file($accessLog), true)),
        ];

        return [$results, $snapshots];
    }

    /**
     * @param Expectation   $expect
     * @param ProbeResponse $response
     */
    private static function check(string $caseId, array $expect, array $response): array
    {
        $failures = [];
        if ($expect['status'] !== $response['status']) {
            $failures[] = sprintf('状态码 %s ≠ 期望 %s（body: %.200s）', $response['status'] ?: '无响应', $expect['status'], $response['body']);
        }
        if (isset($expect['json'])) {
            $decoded = json_decode($response['body'], true);
            if ($decoded !== $expect['json']) {
                $failures[] = sprintf('JSON 响应体 %s ≠ 期望 %s', json_encode($decoded, JSON_UNESCAPED_UNICODE), json_encode($expect['json'], JSON_UNESCAPED_UNICODE));
            }
        }
        if (isset($expect['text']) && $response['body'] !== $expect['text']) {
            $failures[] = sprintf('响应体 %.100s ≠ 期望 %.100s', $response['body'], $expect['text']);
        }
        if (isset($expect['contains']) && !str_contains($response['body'], $expect['contains'])) {
            $failures[] = sprintf('响应体不含 %s（body: %.200s）', $expect['contains'], $response['body']);
        }
        if (isset($expect['content_type']) && !str_contains((string) ($response['headers']['content-type'] ?? ''), $expect['content_type'])) {
            $failures[] = sprintf('Content-Type %.60s 不含 %s', $response['headers']['content-type'] ?? '缺失', $expect['content_type']);
        }
        if (isset($expect['header'])) {
            [$name, $value] = $expect['header'];
            if (($response['headers'][$name] ?? null) !== $value) {
                $failures[] = sprintf('响应头 %s=%.60s ≠ 期望 %s', $name, $response['headers'][$name] ?? '缺失', $value);
            }
        }
        if (isset($expect['header_absent']) && isset($response['headers'][$expect['header_absent']])) {
            $failures[] = sprintf('不应出现响应头 %s=%.60s', $expect['header_absent'], $response['headers'][$expect['header_absent']]);
        }

        return ['id' => $caseId, 'pass' => [] === $failures, 'detail' => implode('；', $failures)];
    }

    /**
     * 跨形态一致性报告：同 case 的状态码与 JSON 解析后的 body 必须一致；
     * swoole 与 php 两个形态由同一 PHP 运行，body 文本也必须逐字节一致.
     *
     * @param array<string, array<string, ProbeResponse>> $snapshots
     */
    private static function compareModes(array $modes, array $snapshots): array
    {
        /** @var array<string, CaseResult> */
        $results = [];
        $caseIds = [];
        foreach ($snapshots as $perMode) {
            foreach ($perMode as $caseId => $_) {
                $caseIds[$caseId] = true;
            }
        }
        foreach (array_keys($caseIds) as $caseId) {
            $reference = null;
            $inconsistent = [];
            foreach ($modes as $mode) {
                $response = $snapshots[$mode][$caseId] ?? null;
                if (null === $response) {
                    $inconsistent[] = "$mode: 无记录";

                    continue;
                }
                $digest = [$response['status'], json_decode($response['body'], true)];
                if (null === $reference) {
                    $reference = [$mode, $digest, $response['body']];

                    continue;
                }
                if ($digest !== $reference[1]) {
                    $inconsistent[] = sprintf('%s: status=%d body=%.80s 与 %s (status=%d) 不一致', $mode, $response['status'], $response['body'], $reference[0], $reference[1][0]);
                }
                if ('frankenphp' !== $mode && 'frankenphp' !== $reference[0] && $response['body'] !== $reference[2]) {
                    $inconsistent[] = sprintf('%s 与 %s 响应体逐字节不一致（%.80s vs %.80s）', $mode, $reference[0], $response['body'], $reference[2]);
                }
            }
            $results['一致性: '.$caseId] = [
                'id' => 'compare:'.$caseId,
                'pass' => [] === $inconsistent,
                'detail' => implode('；', $inconsistent),
            ];
        }

        return $results;
    }

    /**
     * @param array<string, array<string, CaseResult>>    $results
     * @param array<string, array<string, ProbeResponse>> $snapshots
     */
    private static function report(array $modes, array $results, array $snapshots): int
    {
        $compare = self::compareModes($modes, $snapshots);
        echo "===== 汇总 =====\n";
        $failed = 0;
        $total = 0;
        foreach ($modes as $mode) {
            foreach ($results[$mode] ?? [] as $caseId => $result) {
                ++$total;
                $result['pass'] ? 0 : ++$failed;
                if (!$result['pass']) {
                    echo sprintf("  ✗ [%s] %s: %s\n", $mode, $caseId, $result['detail']);
                }
            }
        }
        foreach ($compare as $caseId => $result) {
            ++$total;
            $result['pass'] ? 0 : ++$failed;
            if (!$result['pass']) {
                echo sprintf("  ✗ [跨形态] %s: %s\n", $caseId, $result['detail']);
            }
        }
        echo sprintf("\n%d/%d 通过，形态: %s\n", $total - $failed, $total, implode(', ', $modes));
        if (\in_array('swoole', $modes, true)) {
            $rpcPass = $results['swoole']['rpc-add(POST /rpc 回归断言)']['pass'] ?? false;
            echo $rpcPass
                ? "回归断言：swoole 形态 POST /rpc 可用 ✓（MappedRequestHandler 入口分发器在 worker 重建后保留）\n"
                : "回归断言：swoole 形态 POST /rpc 失败 ✗（疑似 worker 重建绕过了入口分发器）\n";
        }

        return 0 === $failed && $total > 0 ? 0 : 1;
    }

    /**
     * @return array<string, CaseResult>
     */
    private static function allFailed(string $detail): array
    {
        $results = [];
        foreach (['echo-json', 'not-found', 'exception', 'health-route', 'health-mw', 'middleware-get', 'middleware-post', 'rpc-add', 'access-log'] as $caseId) {
            $results[$caseId] = ['id' => $caseId, 'pass' => false, 'detail' => $detail];
        }

        return $results;
    }

    /**
     * @param array{proc: resource, pipes: array<mixed>, stderr: string} $server
     */
    private static function dumpProcessOutput(array $server): string
    {
        $out = '';
        foreach ([$server['stderr'], dirname($server['stderr']).'/server-stdout.log'] as $file) {
            if (is_file($file)) {
                $content = (string) file_get_contents($file);
                if ('' !== trim($content)) {
                    $out .= '---- '.basename($file)."（最后 800 字）----\n".substr($content, -800)."\n";
                }
            }
        }

        return $out;
    }

    /**
     * @param array<string, list<array{proc: resource, pipes: array<mixed>, stderr: string}|array{dir: string, caddyfile: string}>> $servers
     */
    private static function stopAll(array $servers): void
    {
        foreach ($servers as $mode => $pair) {
            [$server, $project] = $pair;
            proc_terminate($server['proc']);
            // 给 swoole 主进程一点时间级联退出 worker
            for ($i = 0; $i < 30; ++$i) {
                $status = proc_get_status($server['proc']);
                if (!$status['running']) {
                    break;
                }
                usleep(100_000);
            }
            proc_close($server['proc']);
            self::removeDir($project['dir']);
        }
    }

    private static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ('.' === $item || '..' === $item) {
                continue;
            }
            $path = $dir.'/'.$item;
            is_dir($path) ? self::removeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    /**
     * 递归拷贝目录（fixture 的 app/ → 临时项目根）.
     */
    private static function copyDir(string $source, string $target): void
    {
        $items = scandir($source) ?: [];
        foreach ($items as $item) {
            if ('.' === $item || '..' === $item) {
                continue;
            }
            $from = $source.'/'.$item;
            $to = $target.'/'.$item;
            if (is_dir($from)) {
                @mkdir($to, 0777, true);
                self::copyDir($from, $to);
            } else {
                copy($from, $to);
            }
        }
    }

    private static function findFrankenPhp(): bool
    {
        foreach (['frankenphp', '/usr/local/bin/frankenphp'] as $candidate) {
            $out = [];
            $code = 1;
            @exec(escapeshellarg($candidate).' version 2>/dev/null', $out, $code);
            if (0 === $code && null !== ($line = $out[0] ?? null)) {
                self::$frankenPhpBin = $candidate;
                echo "  使用 frankenphp: $line\n";

                return true;
            }
        }

        return false;
    }
}
