<?php

/*
 * 趋势对比：本次基准快照 vs 上一份带日期快照（bench-weekly CI 用，本地亦可手动跑）。
 *
 *   php tools/benchmarks/trend.php --current results/2026-12-08.json --previous results/2026-12-01.json
 *   php tools/benchmarks/trend.php --current ... --previous ... --markdown "$GITHUB_STEP_SUMMARY" --color always
 *   php tools/benchmarks/trend.php --current ...            # 无上一份（首跑），仅提示不对比
 *
 * 与 compare.php（vs baseline.json 参考点、回归即非零退出）不同：
 *   - 对比对象是上一份带日期快照（周环比）：两边同为 CI runner + 同 PHP 版本
 *     + 同 Redis 服务，环境同构，偏差可信度高于跨机器对比 baseline；
 *   - 定位是趋势观察、非门禁：默认恒以 0 退出（超阈值只在日志标红 + 写
 *     step summary）；设环境变量 TREND_GATE=1|true 时回归才以 2 退出，
 *     供想把趋势升级为门禁的场合（workflow 顶层 env 一处开关）。
 *
 * 判定规则与 compare.php 共享（lib/Diff.php）：吞吐类跌超阈值 / 耗时类涨
 * 超阈值为回归；幅度在 ±3T 内视为噪声区间，红色标注附复跑提示。
 *
 * 快照文件结构与 baseline.json 同构（run_all.php --snapshot 产出）：
 *   {meta: {...}, proxy: {组: {metrics: {...}}}, di: {...}, cache: {...}}
 */

declare(strict_types=1);

use kuiper\benchmarks\Diff;

require __DIR__.'/lib/Diff.php';

// getopt 用单冒号（值必选）：双冒号可选值只认 --opt=value 等号形式，
// 空格分隔会把值当位置参数丢弃（--previous "" 传空串即表示无上一份）
$options = getopt('', ['current:', 'previous:', 'markdown:', 'threshold:', 'color:']);

$currentFile = (string) ($options['current'] ?? '');
if ('' === $currentFile || !is_file($currentFile)) {
    fwrite(STDERR, "--current 必须指向一份快照文件（run_all.php --snapshot 产出）\n");
    exit(1);
}
$previousFile = (string) ($options['previous'] ?? '');
if ('' !== $previousFile && !is_file($previousFile)) {
    fwrite(STDERR, "--previous 指向的文件不存在：$previousFile\n");
    exit(1);
}
$markdownFile = (string) ($options['markdown'] ?? '');
$threshold = max(1.0, min(200.0, (float) ($options['threshold'] ?? 20.0)));

$colorMode = (string) ($options['color'] ?? 'auto');
$useColor = match ($colorMode) {
    'always' => true,
    'never' => false,
    default => function_exists('posix_isatty') ? posix_isatty(STDOUT) : true,
};
$color = static fn (string $code, string $text): string => $useColor ? "\033[{$code}m{$text}\033[0m" : $text;
$red = static fn (string $t): string => $color('31', $t);
$green = static fn (string $t): string => $color('32', $t);
$yellow = static fn (string $t): string => $color('33', $t);

$current = json_decode((string) file_get_contents($currentFile), true, 512, JSON_THROW_ON_ERROR);

// ---- 无上一份快照（首跑）：只说明现状，不算异常 ----
if ('' === $previousFile) {
    $meta = $current['meta'] ?? [];
    printf("本次快照 %s（HEAD %s，%s）\n", $currentFile,
        substr((string) ($meta['git_head'] ?? '?'), 0, 8),
        substr((string) ($meta['date'] ?? '?'), 0, 10),
    );
    $note = '仓库内尚无更早的带日期快照（首跑）：本次仅入库基准数据，无趋势对比。';
    printf("%s\n", $useColor ? $yellow($note) : $note);
    if ('' !== $markdownFile) {
        file_put_contents($markdownFile, "## 基准趋势\n\n{$note}\n\n".snapshotTable($current)."\n", FILE_APPEND);
    }
    exit(0);
}

$previous = json_decode((string) file_get_contents($previousFile), true, 512, JSON_THROW_ON_ERROR);

$gated = in_array(strtolower((string) getenv('TREND_GATE')), ['1', 'true'], true);
printf(
    "趋势对比 %s（HEAD %s，%s） → %s（HEAD %s，%s）｜阈值 ±%s%%｜%s\n",
    basename($previousFile),
    substr((string) ($previous['meta']['git_head'] ?? '?'), 0, 8),
    substr((string) ($previous['meta']['date'] ?? '?'), 0, 10),
    basename($currentFile),
    substr((string) ($current['meta']['git_head'] ?? '?'), 0, 8),
    substr((string) ($current['meta']['date'] ?? '?'), 0, 10),
    $threshold,
    $gated ? '门禁开（回归退出 2）' : '非门禁',
);

// ---- 逐指标对比（与 compare.php 相同的遍历与判定口径）----
$paths = array_values(array_intersect(['proxy', 'di', 'cache'], array_keys($previous)));
$rows = [];
$regressions = 0;
$improvements = 0;
foreach ($paths as $path) {
    $baseGroups = $previous[$path] ?? [];
    $currentGroups = $current[$path] ?? [];
    foreach ($baseGroups as $groupName => $baseGroup) {
        $currentGroup = $currentGroups[$groupName] ?? null;
        $label = "$path.$groupName";
        if (null === $currentGroup) {
            $rows[] = [$label, '-', '-', '-', $yellow('SKIP（本次缺组）')];
            continue;
        }
        foreach ($baseGroup['metrics'] as $metric => $baseValue) {
            if (!isset($currentGroup['metrics'][$metric])) {
                $rows[] = ["$label.$metric", '-', '-', '-', $yellow('SKIP（缺指标）')];
                continue;
            }
            $currentValue = $currentGroup['metrics'][$metric];
            ['deviation' => $deviation, 'verdict' => $verdict] = Diff::judge($metric, $baseValue, $currentValue, $threshold);
            $status = match ($verdict) {
                Diff::ZERO_BASE => $yellow('基线为 0，跳过'),
                Diff::REGRESSION => Diff::isNoise($deviation, $threshold)
                    ? $red('REGRESSION（可能在噪声区间，建议复跑确认）')
                    : $red('REGRESSION'),
                Diff::IMPROVED => $green('IMPROVED'),
                default => $green('ok'),
            };
            if (Diff::REGRESSION === $verdict) {
                ++$regressions;
            } elseif (Diff::IMPROVED === $verdict) {
                ++$improvements;
            }
            $rows[] = [
                "$label.$metric",
                sprintf('%.4g', $baseValue),
                sprintf('%.4g', $currentValue),
                sprintf('%+.1f%%', $deviation),
                $status,
                $verdict,
                $deviation,
            ];
        }
    }
    foreach ($currentGroups as $groupName => $group) {
        if (!isset($baseGroups[$groupName])) {
            $rows[] = ["$path.$groupName", '-', '-', '-', $yellow('上一份缺组，未对比')];
        }
    }
}

printf("%-40s %12s %12s %10s  %s\n", 'metric', 'previous', 'current', 'dev', 'status');
foreach ($rows as $row) {
    [$a, $b, $c, $d, $e] = $row;
    printf("%-40s %12s %12s %10s  %s\n", $a, $b, $c, $d, $e);
}

$summary = 0 === $regressions
    ? $green("趋势平稳：{$regressions} 项回归 / {$improvements} 项提升")
    : $red("发现 {$regressions} 项回归（含噪声区间）/ {$improvements} 项提升");
printf("%s\n", $summary);

// ---- step summary（markdown 追加写，同一 job 多 step 复用同一文件安全）----
if ('' !== $markdownFile) {
    writeMarkdown($markdownFile, $previousFile, $previous, $currentFile, $current, $threshold, $rows, $regressions, $improvements, $gated);
}

// 非门禁：默认恒 0；TREND_GATE 开启时回归以 2 退出（与 compare.php 的回归退出码一致）
exit($gated && $regressions > 0 ? 2 : 0);

// ---- 输出辅助 ----

/** 本次快照单边数据表（无对比对象时给 summary 一个可读的数据概览） */
function snapshotTable(array $snapshot): string
{
    $meta = $snapshot['meta'] ?? [];
    $lines = [
        sprintf('快照：%s（HEAD %s，PHP %s）',
            substr((string) ($meta['date'] ?? '?'), 0, 10),
            substr((string) ($meta['git_head'] ?? '?'), 0, 8),
            $meta['php_version'] ?? '?'),
        '',
        '| 指标 | 值 |',
        '|------|---:|',
    ];
    foreach (['proxy', 'di', 'cache'] as $path) {
        foreach ($snapshot[$path] ?? [] as $groupName => $group) {
            foreach ($group['metrics'] ?? [] as $metric => $value) {
                $lines[] = sprintf('| %s.%s.%s | %.4g |', $path, $groupName, $metric, (float) $value);
            }
        }
    }

    return implode("\n", $lines);
}

/** @param list<array{0:string,1:string,2:string,3:string,4:string,5:string,6:float}> $rows */
function writeMarkdown(string $file, string $previousFile, array $previous, string $currentFile, array $current, float $threshold, array $rows, int $regressions, int $improvements, bool $gated): void
{
    $prevMeta = $previous['meta'] ?? [];
    $curMeta = $current['meta'] ?? [];
    $lines = [
        '## 基准趋势（bench-weekly）',
        '',
        sprintf('对比 `%s`（HEAD `%s`，%s，PHP %s）→ `%s`（HEAD `%s`，%s，PHP %s），阈值 ±%g%%，%s',
            basename($previousFile), substr((string) ($prevMeta['git_head'] ?? '?'), 0, 8),
            substr((string) ($prevMeta['date'] ?? '?'), 0, 10), $prevMeta['php_version'] ?? '?',
            basename($currentFile), substr((string) ($curMeta['git_head'] ?? '?'), 0, 8),
            substr((string) ($curMeta['date'] ?? '?'), 0, 10), $curMeta['php_version'] ?? '?',
            $threshold, $gated ? '门禁模式（回归即失败）' : '非门禁（趋势观察）'),
        '',
        sprintf('%d 项回归 / %d 项提升 / %d 项正常或跳过',
            $regressions, $improvements, count($rows) - $regressions - $improvements),
        '',
        '| 指标 | 上一份 | 本次 | 偏差 | 状态 |',
        '|------|-------:|-----:|-----:|------|',
    ];
    foreach ($rows as [$metric, $base, $cur, $dev, , $verdict, $deviation]) {
        $status = match ($verdict) {
            Diff::REGRESSION => Diff::isNoise($deviation, $threshold) ? '🔴 回归（噪声区间）' : '🔴 **回归**',
            Diff::IMPROVED => '🟢 提升',
            Diff::ZERO_BASE => '⚪ 跳过（基线为 0）',
            default => '⚪ ok',
        };
        $devCell = Diff::REGRESSION === $verdict ? "**$dev**" : $dev;
        $lines[] = "| `$metric` | $base | $cur | $devCell | $status |";
    }
    $lines[] = '';
    file_put_contents($file, implode("\n", $lines)."\n", FILE_APPEND);
}
