<?php

/*
 * 基准统计工具：hrtime 计时 + 百分位分布 + 结果 JSON 输出。
 *
 * 自建轻量基准（未引入 phpbench）的理由见 tools/benchmarks/README.md。
 */

declare(strict_types=1);

namespace kuiper\benchmarks;

final class Stats
{
    /**
     * 逐次计时执行 $op：先 warmup（结果丢弃），再 iterations 次并记录每次耗时（纳秒）。
     */
    public static function measure(callable $op, int $warmup, int $iterations): array
    {
        for ($i = 0; $i < $warmup; ++$i) {
            $op($i);
        }
        $samples = [];
        for ($i = 0; $i < $iterations; ++$i) {
            $start = hrtime(true);
            $op($i);
            $samples[] = hrtime(true) - $start;
        }

        return $samples;
    }

    /**
     * 纳秒样本数组 → 统计摘要（毫秒）。metrics 是对比脚本消费的核心指标
     * （ops/s 与 mean，两轮复跑偏差 <10%）；details 是分布明细（p95 尾部
     * 噪声大，只作人工参考不参与对比）。
     *
     * @param int[] $samples
     *
     * @return array{metrics: array<string, float>, details: array<string, float>}
     */
    public static function summarize(array $samples): array
    {
        if ([] === $samples) {
            throw new \InvalidArgumentException('no samples');
        }
        $sorted = $samples;
        sort($sorted);
        $totalNs = array_sum($sorted);
        $ms = static fn (float $ns): float => round($ns / 1e6, 4);
        $opsPerSec = round(count($sorted) / ($totalNs / 1e9), 1);

        return [
            'metrics' => [
                'ops_per_sec' => $opsPerSec,
                'mean_ms' => $ms($totalNs / count($sorted)),
            ],
            'details' => [
                'iterations' => count($sorted),
                'total_ms' => $ms($totalNs),
                'p50_ms' => $ms(self::percentile($sorted, 50)),
                'p95_ms' => $ms(self::percentile($sorted, 95)),
                'p99_ms' => $ms(self::percentile($sorted, 99)),
                'min_ms' => $ms($sorted[0]),
                'max_ms' => $ms($sorted[count($sorted) - 1]),
            ],
        ];
    }

    /**
     * 手工计时的场景（如 DI 容器一次迭代里拆 build/first get/second get 三段）：
     * 直接把各段纳秒样本分别 summarize。
     */
    public static function timeCall(callable $op): int
    {
        $start = hrtime(true);
        $op();

        return hrtime(true) - $start;
    }

    private static function percentile(array $sorted, int $p): float
    {
        $n = count($sorted);
        if (1 === $n) {
            return (float) $sorted[0];
        }
        $rank = ($p / 100) * ($n - 1);
        $lo = (int) floor($rank);
        $hi = (int) ceil($rank);
        if ($lo === $hi) {
            return (float) $sorted[$lo];
        }

        return $sorted[$lo] + ($sorted[$hi] - $sorted[$lo]) * ($rank - $lo);
    }

    /**
     * 输出人类可读表格并返回组结构（写 JSON 用）。
     *
     * @param array<string, array{metrics: array<string, float>, details: array<string, float>}> $groups
     */
    public static function renderGroups(string $title, array $groups): void
    {
        printf("\n== %s ==\n", $title);
        printf("%-28s %14s %14s %14s\n", 'group/metric', 'value', 'p50(ms)', 'p95(ms)');
        foreach ($groups as $name => $group) {
            $details = $group['details'];
            $multi = count($group['metrics']) > 1;
            foreach ($group['metrics'] as $metric => $value) {
                $isThroughput = str_ends_with($metric, 'ops_per_sec');
                $label = $multi
                    ? $name.'.'.str_replace(['_ops_per_sec', '_ms'], '', $metric)
                    : $name;
                printf(
                    "%-28s %14s %14s %14s\n",
                    $label,
                    $isThroughput ? number_format($value).' ops/s' : sprintf('%.4f ms', $value),
                    $isThroughput && isset($details['p50_ms']) ? sprintf('%.4f', $details['p50_ms']) : '-',
                    $isThroughput && isset($details['p95_ms']) ? sprintf('%.4f', $details['p95_ms']) : '-',
                );
            }
        }
    }

    /**
     * 基准环境信息（baseline.json 的 meta 与每个结果文件的 meta）。
     */
    public static function environment(): array
    {
        $cpu = '';
        if (is_readable('/proc/cpuinfo')) {
            foreach (file('/proc/cpuinfo', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                if (str_starts_with((string) $line, 'model name')) {
                    $cpu = trim(substr($line, (int) strpos($line, ':') + 1));
                    break;
                }
            }
        }

        return [
            'date' => date(DATE_ATOM),
            'php_version' => PHP_VERSION,
            'swoole_version' => phpversion('swoole') ?: null,
            'ext_redis_version' => phpversion('redis') ?: null,
            'os' => php_uname('s').' '.php_uname('r'),
            'cpu' => $cpu,
            'git_head' => trim((string) shell_exec('git rev-parse HEAD 2>/dev/null')) ?: null,
            'git_branch' => trim((string) shell_exec('git rev-parse --abbrev-ref HEAD 2>/dev/null')) ?: null,
        ];
    }

    /**
     * 写结果文件：tools/benchmarks/results/<path>.json。
     *
     * @param array<string, array{metrics: array<string, float>, details: array<string, float>}> $groups
     */
    public static function writeResult(string $path, array $groups, ?string $jsonFile = null): string
    {
        $jsonFile ??= __DIR__.'/../results/'.$path.'.json';
        $dir = dirname($jsonFile);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($jsonFile, json_encode([
            'path' => $path,
            'meta' => self::environment(),
            'groups' => $groups,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        printf("结果已写入 %s\n", realpath($jsonFile));

        return $jsonFile;
    }
}
