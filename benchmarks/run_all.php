<?php

/*
 * 基准运行入口：默认跑全部三条路径，也可只跑单条。
 *
 *   php benchmarks/run_all.php                  # 全部（proxy di cache）
 *   php benchmarks/run_all.php proxy            # 单路径
 *   php benchmarks/run_all.php --write-baseline # 跑完后刷新 baseline.json
 *
 * 基准必须关闭 Xdebug（其 512 栈深限制会杀掉深依赖链的解析，且影响性能），
 * 这里统一以 `php -d xdebug.mode=off` 子进程执行各 bench 脚本。
 */

declare(strict_types=1);

const BENCH_PATHS = ['proxy', 'di', 'cache'];

$arguments = array_slice($argv, 1);
$writeBaseline = in_array('--write-baseline', $arguments, true);
$paths = array_values(array_filter($arguments, static fn (string $a): bool => !str_starts_with($a, '--')));
if ([] === $paths) {
    $paths = BENCH_PATHS;
}
$unknown = array_diff($paths, BENCH_PATHS);
if ([] !== $unknown) {
    fwrite(STDERR, '未知路径：'.implode(', ', $unknown).'（可选：'.implode('|', BENCH_PATHS)."）\n");
    exit(1);
}

$phpBinary = PHP_BINARY;
foreach ($paths as $path) {
    $command = sprintf(
        '%s -d xdebug.mode=off %s/bench_%s.php 2>&1',
        escapeshellarg($phpBinary),
        escapeshellarg(__DIR__),
        $path,
    );
    passthru($command, $exitCode);
    if (0 !== $exitCode) {
        fwrite(STDERR, "bench_$path 失败（exit $exitCode）\n");
        exit($exitCode);
    }
}

if ($writeBaseline) {
    $baseline = ['meta' => null];
    foreach (BENCH_PATHS as $path) {
        $resultFile = __DIR__."/results/$path.json";
        if (!is_file($resultFile)) {
            fwrite(STDERR, "缺少 $resultFile，baseline 未刷新\n");
            exit(1);
        }
        $result = json_decode((string) file_get_contents($resultFile), true, 512, JSON_THROW_ON_ERROR);
        $baseline['meta'] ??= $result['meta'];
        $baseline[$path] = $result['groups'];
    }
    $baselineFile = __DIR__.'/baseline.json';
    file_put_contents($baselineFile, json_encode($baseline, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    printf("baseline 已刷新：%s\n", $baselineFile);
}
