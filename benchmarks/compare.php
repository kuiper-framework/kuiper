<?php

/*
 * 对比脚本：当前基准结果 vs benchmarks/baseline.json。
 *
 *   php benchmarks/compare.php                     # 缺结果则现场跑基准，再对比
 *   php benchmarks/compare.php --no-run            # 只对比已有 results/*.json
 *   php benchmarks/compare.php --path proxy        # 只对比单路径
 *   php benchmarks/compare.php --threshold 10      # 回归阈值改 ±10%（默认 ±20%）
 *
 * 判定（阈值 T）：
 *   - ops_per_sec（吞吐）：跌幅超 T% 标红（回归），涨幅超 T% 标绿（提升）
 *   - *_ms（耗时）：涨幅超 T% 标红（回归），跌幅超 T% 标绿
 *   - 超阈值但幅度在 ±3T 内标黄提示（基准噪声区间，建议复跑确认）
 *
 * baseline.json 只记录一次「当前性能」快照；有意更新时跑
 * `just bench-write-baseline`（run_all.php --write-baseline）。
 */

declare(strict_types=1);

const BENCH_PATHS = ['proxy', 'di', 'cache'];

$options = getopt('', ['path:', 'threshold:', 'no-run']);
$paths = isset($options['path'])
    ? array_values(array_intersect(BENCH_PATHS, explode(',', (string) $options['path'])))
    : BENCH_PATHS;
if ([] === $paths) {
    fwrite(STDERR, "--path 无有效值（可选：".implode('|', BENCH_PATHS)."）\n");
    exit(1);
}
$threshold = max(1.0, min(200.0, (float) ($options['threshold'] ?? 20.0)));
$noRun = isset($options['no-run']);

$baselineFile = __DIR__.'/baseline.json';
if (!is_file($baselineFile)) {
    fwrite(STDERR, "缺少 $baselineFile：先跑 just bench-write-baseline 生成基线\n");
    exit(1);
}
$baseline = json_decode((string) file_get_contents($baselineFile), true, 512, JSON_THROW_ON_ERROR);

$phpBinary = PHP_BINARY;
foreach ($paths as $path) {
    $resultFile = __DIR__."/results/$path.json";
    if (!is_file($resultFile)) {
        if ($noRun) {
            fwrite(STDERR, "缺少 $resultFile（--no-run 模式不现场跑基准），跳过 $path\n");
            continue;
        }
        passthru(sprintf(
            '%s -d xdebug.mode=off %s/bench_%s.php 2>&1',
            escapeshellarg($phpBinary),
            escapeshellarg(__DIR__),
            $path,
        ), $exitCode);
        if (0 !== $exitCode) {
            fwrite(STDERR, "bench_$path 失败（exit $exitCode）\n");
            exit($exitCode);
        }
    }
}

$useColor = function_exists('posix_isatty') ? posix_isatty(STDOUT) : true;
$color = static fn (string $code, string $text): string => $useColor ? "\033[{$code}m{$text}\033[0m" : $text;
$red = static fn (string $t): string => $color('31', $t);
$green = static fn (string $t): string => $color('32', $t);
$yellow = static fn (string $t): string => $color('33', $t);

printf(
    "对比基线 %s（HEAD %s，%s）｜阈值 ±%s%%\n",
    'benchmarks/baseline.json',
    substr((string) ($baseline['meta']['git_head'] ?? '?'), 0, 8),
    substr((string) ($baseline['meta']['date'] ?? '?'), 0, 10),
    $threshold,
);

$hasRegression = false;
$rows = [];
foreach ($paths as $path) {
    $resultFile = __DIR__."/results/$path.json";
    if (!is_file($resultFile)) {
        $rows[] = [$path, '-', '-', '-', $yellow('SKIP（无结果文件）')];
        continue;
    }
    $result = json_decode((string) file_get_contents($resultFile), true, 512, JSON_THROW_ON_ERROR);
    $baseGroups = $baseline[$path] ?? [];
    $currentGroups = $result['groups'] ?? [];

    foreach ($baseGroups as $groupName => $baseGroup) {
        $currentGroup = $currentGroups[$groupName] ?? null;
        if (null === $currentGroup) {
            $rows[] = ["$path.$groupName", '-', '-', '-', $yellow('SKIP（新结果缺组）')];
            continue;
        }
        foreach ($baseGroup['metrics'] as $metric => $baseValue) {
            if (!isset($currentGroup['metrics'][$metric])) {
                $rows[] = ["$path.$groupName.$metric", '-', '-', '-', $yellow('SKIP（缺指标）')];
                continue;
            }
            $currentValue = $currentGroup['metrics'][$metric];
            if (0.0 === (float) $baseValue) {
                $rows[] = ["$path.$groupName.$metric", $baseValue, $currentValue, '-', $yellow('基线为 0，跳过')];
                continue;
            }
            $deviation = ($currentValue - $baseValue) / $baseValue * 100.0;
            $isThroughput = str_ends_with($metric, 'ops_per_sec');
            $worse = $isThroughput ? $deviation < -$threshold : $deviation > $threshold;
            $better = $isThroughput ? $deviation > $threshold : $deviation < -$threshold;
            if ($worse) {
                // 阈值 3 倍以内可能是基准噪声，红色标注附复跑提示；超出判定实锤回归
                $status = abs($deviation) <= 3 * $threshold
                    ? $red('REGRESSION（可能在噪声区间，建议复跑确认）')
                    : $red('REGRESSION');
                $hasRegression = true;
            } elseif ($better) {
                $status = $green('IMPROVED');
            } else {
                $status = $green('ok');
            }
            $rows[] = [
                "$path.$groupName.$metric",
                sprintf('%.4g', $baseValue),
                sprintf('%.4g', $currentValue),
                sprintf('%+.1f%%', $deviation),
                $status,
            ];
        }
    }
    foreach ($currentGroups as $groupName => $group) {
        if (!isset($baseGroups[$groupName])) {
            $rows[] = ["$path.$groupName", '-', '-', '-', $yellow('基线缺组，未对比')];
        }
    }
}

printf("%-34s %12s %12s %10s  %s\n", 'metric', 'baseline', 'current', 'dev', 'status');
foreach ($rows as [$a, $b, $c, $d, $e]) {
    printf("%-34s %12s %12s %10s  %s\n", $a, $b, $c, $d, $e);
}

printf("\n环境对比：baseline PHP %s / 当前 PHP %s\n",
    $baseline['meta']['php_version'] ?? '?',
    PHP_VERSION,
);

exit($hasRegression ? 2 : 0);
