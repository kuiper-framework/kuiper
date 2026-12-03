<?php

/*
 * ip-server ↔ ip-server-client 跨版本互操作矩阵 runner（#25）.
 *
 * 把两轮 minikube 手工验证（报告见 /home/yewenbin/orca/workspaces/ipx/report）
 * 固化为本机可重复执行的矩阵：client 侧（v0.8 / v0.9 分支）× server 侧
 * （v0.8 master / v0.9 feat 分支）× 3 IP（公网成功 ×2 + 私有段业务错误）。
 *
 * 组成：
 *   - 4 个 detached worktree（从两仓分支引用创建，不触碰原仓工作区）
 *   - 1 个本地 mock 上游桩（复刻 minikube aliyun-ip-mock 的 nginx 行为）
 *   - 2 个本地 server（A：v0.8 swoole 形态；B：v0.9 php -S 形态）
 *   - 4 组合 × 3 IP 的 client CLI 调用与断言
 *
 * 断言（kuiper 0.9.4 起的新语义：上游业务错误码原样透传，1011402/1011403
 * 不再归并 1011400——ip-server 两分支均已修复）：
 *   - 成功 IP：JSON 字段完整（七个字段精确值）
 *   - 私有 IP：stdout「查询失败：错误码 1011402」
 *   - 版本一致性：各 worktree composer.lock 的 kuiper/* 版本无 0.8/0.9 混搭
 *
 * 用法：
 *   php tests/e2e/interop/run.php [--ip-server=<path>] [--ip-client=<path>]
 *       [--base-port=18101] [--redis-host=<host>] [--keep]
 *
 * 前提（详见 README.md）：
 *   - 两仓本地 checkout（默认 /home/yewenbin/work/common-services/{ip-server,ip-server-client}）
 *   - ext-swoole（server A 为 v0.8 swoole 形态）
 *   - redis 实例（v0.8 缓存驱动依赖，默认本机 6379）
 *   - composer 网络（packagist 可达；vendor 缓存后重复运行不再拉取）
 *
 * 不破坏本机环境：所有 worktree / 日志 / mock 进程都在临时目录与指定端口段，
 * 结束后清理（--keep 保留排障）。
 */

declare(strict_types=1);

require_once dirname(__DIR__).'/server-modes/src-runner/HttpProbe.php';

use KuiperE2e\Runner\HttpProbe;

exit(InteropRunner::main($argv));

final class InteropRunner
{
    private const WORKTREES = [
        'server-master' => ['repo' => 'ip-server', 'ref' => 'master'],
        'server-v09' => ['repo' => 'ip-server', 'ref' => 'feat/kuiper-v9-otel'],
        'client-v08' => ['repo' => 'ip-server-client', 'ref' => 'feature/kuiper-v08-client'],
        'client-v09' => ['repo' => 'ip-server-client', 'ref' => 'feature/kuiper-v09-otel'],
    ];

    private const SUCCESS_IPS = ['8.8.8.8', '1.1.1.1'];

    private const BUSINESS_ERROR_IP = '192.168.1.1';

    private const EXPECTED_FIELDS = [
        'longitude' => 120.13,
        'latitude' => 30.26,
        'country' => '中国',
        'province' => '浙江省',
        'city' => '杭州市',
        'district' => '西湖区',
        'districtCode' => '330100',
    ];

    /** @var array<string, resource> client/server 进程（name => proc） */
    private static array $processes = [];

    public static function main(array $argv): int
    {
        $opt = self::parseArgs($argv);
        $ports = [
            'mock' => $opt['base-port'],
            'serverA' => $opt['base-port'] + 1,
            'serverB' => $opt['base-port'] + 2,
        ];
        foreach ($ports as $port) {
            if (HttpProbe::portInUse($port)) {
                fwrite(STDERR, sprintf("错误：端口 %d 已被占用，请用 --base-port 换端口段\n", $port));

                return 2;
            }
        }

        $repos = [
            'ip-server' => $opt['ip-server'],
            'ip-server-client' => $opt['ip-client'],
        ];
        foreach ($repos as $repo => $path) {
            if (!is_dir($path.'/.git')) {
                fwrite(STDERR, sprintf("错误：%s 仓库不存在（%s），用 --ip-server / --ip-client 指定\n", $repo, $path));

                return 2;
            }
        }

        $root = sys_get_temp_dir().'/kuiper-interop-matrix';
        echo "ip-server ↔ ip-server-client 跨版本互操作矩阵\n";
        echo "  ip-server:        {$repos['ip-server']}\n";
        echo "  ip-server-client: {$repos['ip-server-client']}\n";
        echo "  工作目录:         $root\n";
        echo "  端口:             mock={$ports['mock']} serverA={$ports['serverA']} serverB={$ports['serverB']}\n\n";

        try {
            $worktrees = self::prepareWorktrees(self::WORKTREES, $repos, $root);
            $versionViolations = self::checkVersions($worktrees);

            self::startMock(__DIR__.'/mock-aliyun-ip.php', $ports['mock']);
            self::startServerA($worktrees['server-master']['dir'], $ports['serverA'], $ports['mock'], $opt['redis-host']);
            self::startServerB($worktrees['server-v09']['dir'], $ports['serverB'], $ports['mock']);

            $ready = true;
            foreach ($ports as $role => $port) {
                if (!self::waitTcpReady($port)) {
                    echo "  [✗] $role (port $port) 未就绪\n";
                    $ready = false;
                }
            }
            if (!$ready) {
                return self::report([], $versionViolations);
            }
            sleep(2); // swoole worker 重建与文件缓存初始化的缓冲

            $results = self::runMatrix($worktrees, $ports);

            return self::report($results, $versionViolations);
        } finally {
            if (!$opt['keep']) {
                self::stopProcesses();
                self::removeWorktrees(self::WORKTREES, $repos, $root);
            } else {
                echo "--keep：进程与 worktree 保留（{$root}），排障后请清理\n";
            }
        }
    }

    /**
     * @return array{ip-server: string, ip-client: string, base-port: int, redis-host: ?string, keep: bool}
     */
    private static function parseArgs(array $argv): array
    {
        $args = [
            'ip-server' => '/home/yewenbin/work/common-services/ip-server',
            'ip-client' => '/home/yewenbin/work/common-services/ip-server-client',
            'base-port' => 18101,
            'redis-host' => null,
            'keep' => false,
        ];
        foreach (\array_slice($argv, 1) as $arg) {
            if (preg_match('/^--ip-server=(.+)$/', $arg, $m)) {
                $args['ip-server'] = $m[1];
            } elseif (preg_match('/^--ip-client=(.+)$/', $arg, $m)) {
                $args['ip-client'] = $m[1];
            } elseif (preg_match('/^--base-port=(\d+)$/', $arg, $m)) {
                $args['base-port'] = (int) $m[1];
            } elseif (preg_match('/^--redis-host=(.+)$/', $arg, $m)) {
                $args['redis-host'] = $m[1];
            } elseif ('--keep' === $arg) {
                $args['keep'] = true;
            } else {
                fwrite(STDERR, "未知参数 $arg\n");
                exit(2);
            }
        }

        return $args;
    }

    /**
     * 创建（或复用）detached worktree 并确保 vendor 就绪.
     *
     * @param array<string, array{repo: string, ref: string}> $defs
     * @param array<string, string>                           $repos
     *
     * @return array<string, array{dir: string, ref: string}>
     */
    private static function prepareWorktrees(array $defs, array $repos, string $root): array
    {
        $worktrees = [];
        foreach ($defs as $key => ['repo' => $repo, 'ref' => $ref]) {
            $dir = "$root/$key";
            if (is_file($dir.'/.git')) {
                echo "  复用 worktree: $dir\n";
            } else {
                @mkdir($dir, 0777, true);
                passthru(sprintf(
                    'git -C %s worktree add --detach %s %s 2>&1 | tail -1',
                    escapeshellarg($repos[$repo]),
                    escapeshellarg($dir),
                    escapeshellarg($ref)
                ));
            }
            if (!is_file($dir.'/vendor/autoload.php')) {
                echo "  composer install: {$key}（首次运行需网络）\n";
                $logFile = "$root/composer-install-$key.log";
                $code = 0;
                passthru(sprintf(
                    'cd %s && composer install --no-dev -o --no-interaction --prefer-dist > %s 2>&1',
                    escapeshellarg($dir),
                    escapeshellarg($logFile)
                ), $code);
                if (0 !== $code) {
                    fwrite(STDERR, "composer install 失败（{$key}），日志：$logFile\n");
                    exit(2);
                }
            }
            $worktrees[$key] = ['dir' => $dir, 'ref' => $ref];
        }

        return $worktrees;
    }

    /**
     * kuiper/* 版本无混搭：v0.8 worktree 全 0.8.x，v0.9 worktree 全 0.9.x.
     *
     * @param array<string, array{dir: string, ref: string}> $worktrees
     *
     * @return array<string, string> key => 违规描述（空数组即全部通过）
     */
    private static function checkVersions(array $worktrees): array
    {
        $violations = [];
        $expectation = ['server-master' => '0.8', 'server-v09' => '0.9', 'client-v08' => '0.8', 'client-v09' => '0.9'];
        foreach ($expectation as $key => $major) {
            $lockFile = $worktrees[$key]['dir'].'/composer.lock';
            if (!is_file($lockFile)) {
                $violations[$key] = 'composer.lock 缺失';

                continue;
            }
            $lock = json_decode((string) file_get_contents($lockFile), true);
            $kuiperVersions = [];
            foreach (array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []) as $pkg) {
                $name = (string) $pkg['name'];
                // component-installer 是 composer 插件工具包，版本号体系（0.1.x）
                // 与框架主版本（0.8/0.9）无关，不参与混搭检查
                if (str_starts_with($name, 'kuiper/') && 'kuiper/component-installer' !== $name) {
                    $kuiperVersions[$name] = (string) $pkg['version'];
                }
            }
            $mismatched = array_filter($kuiperVersions, static fn (string $v): bool => !str_starts_with(ltrim($v, 'v'), $major.'.'));
            if ($mismatched) {
                $violations[$key] = sprintf('期望 %s.x，发现混搭：%s', $major, json_encode($mismatched, JSON_UNESCAPED_SLASHES));
            }
            echo sprintf("  版本一致性 %s: kuiper/* %d 个包，%s\n", $key, \count($kuiperVersions), $mismatched ? '混搭 ✗' : '全 '.$major.'.x ✓');
        }

        return $violations;
    }

    private static function startMock(string $script, int $port): void
    {
        self::spawn('mock', ['php', '-S', '127.0.0.1:'.$port, $script], sys_get_temp_dir());
    }

    private static function startServerA(string $dir, int $port, int $mockPort, ?string $redisHost): void
    {
        @mkdir($dir.'/logs', 0777, true);
        self::spawn('serverA', ['php', 'src/index.php'], $dir, [
            'APP_JSONRPC_PORT' => (string) $port,
            'APP_ALIYUN_IP_ENDPOINT' => 'http://127.0.0.1:'.$mockPort,
            'APP_ALIYUN_IP_APPCODE' => 'mock',
            'REDIS_HOST' => $redisHost ?? '127.0.0.1',
            'REDIS_PORT' => '6379',
            'APP_CACHE_PREFIX' => 'InteropA',
            'LOGGING_PATH' => $dir.'/logs',
        ]);
    }

    private static function startServerB(string $dir, int $port, int $mockPort): void
    {
        @mkdir($dir.'/logs', 0777, true);
        self::spawn('serverB', ['php', '-S', '127.0.0.1:'.$port, 'public/index.php'], $dir, [
            // 关键：对 v0.8 客户端必须显式 tars codec（漏配不报错、静默空字段，
            // 见 minikube 报告 §7 的对照实验）
            'RPC_SERVER_CODEC' => 'tars',
            'CACHE_REDIS_ENABLED' => 'false',
            'CACHE_FILE_ENABLED' => 'true',
            'CACHE_NAMESPACE' => 'InteropB',
            'OTEL_ENABLED' => 'false',
            'LOGGING_PATH' => $dir.'/logs',
            'APP_ALIYUN_IP_ENDPOINT' => 'http://127.0.0.1:'.$mockPort,
            'APP_ALIYUN_IP_APPCODE' => 'mock',
        ]);
    }

    /**
     * @param list<string>          $cmd
     * @param array<string, string> $env
     */
    private static function spawn(string $name, array $cmd, string $cwd, array $env = []): void
    {
        $fullEnv = [
            'PATH' => $_SERVER['PATH'] ?? getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'HOME' => $_SERVER['HOME'] ?? getenv('HOME') ?: sys_get_temp_dir(),
        ] + $env;
        $proc = proc_open($cmd, [1 => ['file', "$cwd/$name-stdout.log", 'w'], 2 => ['file', "$cwd/$name-stderr.log", 'w']], $pipes, $cwd, $fullEnv);
        if (!\is_resource($proc)) {
            throw new RuntimeException("无法启动 {$name}：".implode(' ', $cmd));
        }
        self::$processes[$name] = $proc;
    }

    private static function waitTcpReady(int $port, int $timeoutSeconds = 20): bool
    {
        $deadline = microtime(true) + $timeoutSeconds;
        do {
            $conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.5);
            if (\is_resource($conn)) {
                fclose($conn);

                return true;
            }
            usleep(200_000);
        } while (microtime(true) < $deadline);

        return false;
    }

    /**
     * 4 组合 × 3 IP 矩阵.
     *
     * @param array<string, array{dir: string, ref: string}> $worktrees
     * @param array<string, int>                             $ports
     *
     * @return array<string, array{id: string, pass: bool, detail: string, output: string}>
     */
    private static function runMatrix(array $worktrees, array $ports): array
    {
        $results = [];
        foreach (['client-v08', 'client-v09'] as $clientKey) {
            foreach (['server-master' => $ports['serverA'], 'server-v09' => $ports['serverB']] as $serverKey => $serverPort) {
                foreach ([...self::SUCCESS_IPS, self::BUSINESS_ERROR_IP] as $ip) {
                    $caseId = "$clientKey → $serverKey $ip";
                    $results[$caseId] = self::runClient($worktrees[$clientKey]['dir'], $clientKey, $serverPort, $ip, $caseId);
                }
            }
        }

        return $results;
    }

    /**
     * 跑一次 client CLI 查询并断言输出.
     *
     * @return array{id: string, pass: bool, detail: string, output: string}
     */
    private static function runClient(string $clientDir, string $clientKey, int $serverPort, string $ip, string $caseId): array
    {
        if ('client-v08' === $clientKey) {
            // v0.8 的 endpoint env：JSONRPC_CLIENT_ + 接口全类名（大写、\ 与 . 转 _）+ __ENDPOINT
            $env = ['JSONRPC_CLIENT_WINWIN_IP_CLIENT_INTEGRATION_IP_IPSERVANT__ENDPOINT' => 'http://127.0.0.1:'.$serverPort];
        } else {
            // v0.9 的 endpoint env：RPC_{NS}_{SERVICE}__HOST/__PORT（PATH 默认 /rpc，
            // v0.8 server 按端口分发所以 /rpc 同样可达）
            $env = ['RPC_WINWIN_IP_IPOBJ__HOST' => '127.0.0.1', 'RPC_WINWIN_IP_IPOBJ__PORT' => (string) $serverPort];
        }

        // -d variables_order=EGPCS：client 的 JsonRpcClientFactory::envOptions
        // 只遍历 $_ENV，CLI 默认 variables_order=GPCS 不含 E，proc 环境变量
        // 进不了 $_ENV——这是本脚本调试中真实踩到的坑（minikube 客户端镜像
        // 的 php.ini 配了 EGPCS，本地必须显式对齐）
        $envPrefix = 'env '.implode(' ', array_map(
            static fn (string $k, string $v): string => escapeshellarg("$k=$v"),
            array_keys($env),
            array_values($env)
        ));
        $cmd = sprintf(
            '%s php -d variables_order=EGPCS src/index.php query %s --json 2>/dev/null',
            $envPrefix,
            escapeshellarg($ip)
        );

        $pipes = [];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $clientDir);
        if (!\is_resource($proc)) {
            return ['id' => $caseId, 'pass' => false, 'detail' => '无法启动 client 进程', 'output' => ''];
        }
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);

        return self::assertClientOutput($caseId, $ip, $stdout);
    }

    /**
     * @return array{id: string, pass: bool, detail: string, output: string}
     */
    private static function assertClientOutput(string $caseId, string $ip, string $stdout): array
    {
        $trimmed = trim($stdout);
        $decoded = json_decode($trimmed, true);

        if (self::BUSINESS_ERROR_IP === $ip) {
            // 新语义：上游业务错误码（1011402 非公共IP）原样透传，不再归并 1011400
            if (preg_match('/查询失败：错误码 (\d+)/', $trimmed, $m)) {
                $pass = '1011402' === $m[1];
                $detail = $pass ? '' : sprintf('错误码 %s ≠ 期望 1011402（0.9.4 起业务错误码原样透传）', $m[1]);

                return ['id' => $caseId, 'pass' => $pass, 'detail' => $detail, 'output' => $trimmed];
            }

            return ['id' => $caseId, 'pass' => false, 'detail' => 'stdout 未匹配「查询失败：错误码 N」格式', 'output' => $trimmed];
        }

        if (\is_array($decoded)) {
            $missing = [];
            foreach (self::EXPECTED_FIELDS as $field => $value) {
                $actual = $decoded[$field] ?? null;
                if (\is_float($value) ? abs(((float) $actual) - $value) > 1e-9 : $actual !== $value) {
                    $missing[] = sprintf('%s=%s（期望 %s）', $field, var_export($actual, true), var_export($value, true));
                }
            }

            return ['id' => $caseId, 'pass' => [] === $missing, 'detail' => implode('；', $missing), 'output' => $trimmed];
        }

        return ['id' => $caseId, 'pass' => false, 'detail' => 'stdout 不是 JSON（client 调用失败）', 'output' => $trimmed];
    }

    /**
     * @param array<string, array{id: string, pass: bool, detail: string, output: string}> $results
     * @param array<string, string>                                                        $versionViolations
     */
    private static function report(array $results, array $versionViolations): int
    {
        echo "\n===== 汇总 =====\n";
        $failed = 0;
        $total = \count($results);
        foreach ($results as $caseId => $result) {
            if (!$result['pass']) {
                ++$failed;
                echo sprintf("  ✗ %s: %s\n    输出: %.200s\n", $caseId, $result['detail'], $result['output']);
            }
        }
        foreach ($versionViolations as $key => $msg) {
            ++$total;
            ++$failed;
            echo sprintf("  ✗ 版本一致性 %s: %s\n", $key, $msg);
        }
        echo sprintf("\n%d/%d 通过\n", $total - $failed, $total);

        return 0 === $failed && $total > 0 ? 0 : 1;
    }

    private static function stopProcesses(): void
    {
        foreach (self::$processes as $proc) {
            proc_terminate($proc);
        }
        usleep(500_000);
        foreach (self::$processes as $proc) {
            $status = proc_get_status($proc);
            if ($status['running']) {
                proc_terminate($proc, 9);
            }
            proc_close($proc);
        }
        self::$processes = [];
    }

    /**
     * @param array<string, array{repo: string, ref: string}> $defs
     * @param array<string, string>                           $repos
     */
    private static function removeWorktrees(array $defs, array $repos, string $root): void
    {
        foreach (array_keys($defs) as $key) {
            $dir = "$root/$key";
            if (is_file($dir.'/.git')) {
                passthru(sprintf(
                    'git -C %s worktree remove --force %s 2>/dev/null',
                    escapeshellarg($repos[self::WORKTREES[$key]['repo']]),
                    escapeshellarg($dir)
                ));
            }
            // worktree 里还有 runner 写的 logs/*.log（untracked），remove 可能
            // 拒删；git 记录已清，物理目录兜底删除
            if (is_dir($dir)) {
                self::removeDir($dir);
            }
        }
        // root 下还剩 composer-install-*.log，一并清掉后删除空 root
        foreach (glob("$root/composer-install-*.log") ?: [] as $log) {
            @unlink($log);
        }
        @rmdir($root);
    }

    private static function removeDir(string $dir): void
    {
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
}
