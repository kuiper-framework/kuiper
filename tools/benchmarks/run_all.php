<?php

/*
 * 基准运行入口：默认跑全部三条路径，也可只跑单条。
 *
 *   php tools/benchmarks/run_all.php                  # 全部（proxy di cache）
 *   php tools/benchmarks/run_all.php proxy            # 单路径
 *   php tools/benchmarks/run_all.php --write-baseline # 跑完后刷新 baseline.json
 *   php tools/benchmarks/run_all.php --snapshot PATH  # 跑完后合并三份结果写一份带日期快照
 *
 * 基准必须关闭 Xdebug（其 512 栈深限制会杀掉深依赖链的解析，且影响性能），
 * 这里统一以 `php -d xdebug.mode=off` 子进程执行各 bench 脚本。
 */

declare(strict_types=1);

const BENCH_PATHS = ['proxy', 'di', 'cache'];

$arguments = array_slice($argv, 1);
$writeBaseline = in_array('--write-baseline', $arguments, true);
$snapshotFile = null;
$positional = [];
for ($i = 0, $n = count($arguments); $i < $n; ++$i) {
    if ('--snapshot' === $arguments[$i]) {
        $snapshotFile = $arguments[++$i] ?? null;
        if (null === $snapshotFile || str_starts_with($snapshotFile, '--')) {
            fwrite(STDERR, "--snapshot 需要一个输出路径参数（如 --snapshot results/2026-12-08.json）\n");
            exit(1);
        }
        continue;
    }
    if (str_starts_with($arguments[$i], '--')) {
        continue; // --write-baseline 等开关
    }
    $positional[] = $arguments[$i];
}
$paths = [] === $positional ? BENCH_PATHS : $positional;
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
        fwrite(STDERR, "bench_{$path} 失败（exit {$exitCode}）\n");
        exit($exitCode);
    }
}

if ($writeBaseline) {
    writeMerged(__DIR__.'/baseline.json');
}
if (null !== $snapshotFile) {
    writeMerged($snapshotFile);
}

/**
 * 把 results/{proxy,di,cache}.json 合并为一份 baseline.json 同构的文件
 * （{meta, proxy: groups, di: groups, cache: groups}），供 baseline 刷新
 * 与带日期趋势快照（bench-weekly CI）共用。
 */
function writeMerged(string $targetFile): void
{
    $merged = ['meta' => null];
    foreach (BENCH_PATHS as $path) {
        $resultFile = __DIR__."/results/$path.json";
        if (!is_file($resultFile)) {
            fwrite(STDERR, "缺少 {$resultFile}，合并未写入\n");
            exit(1);
        }
        $result = json_decode((string) file_get_contents($resultFile), true, 512, JSON_THROW_ON_ERROR);
        $merged['meta'] ??= $result['meta'];
        $merged[$path] = $result['groups'];
    }
    file_put_contents($targetFile, json_encode($merged, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    printf("已写入 %s\n", $targetFile);
}
