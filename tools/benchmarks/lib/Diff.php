<?php

/*
 * 基准指标判定：对比脚本（compare.php / trend.php）共享的回归判定规则。
 *
 * 单一事实源：吞吐/耗时两类指标的方向语义、阈值判定、噪声区间都在这里，
 * 两个对比脚本只负责读取数据与展示（着色 / 表格 / 退出码），保证
 * 「超阈值」的判定口径不会在两个脚本间漂移。
 */

declare(strict_types=1);

namespace kuiper\benchmarks;

final class Diff
{
    /** 基线值为 0，无法计算偏差 */
    public const ZERO_BASE = 'zero-base';

    /** 回归：吞吐跌幅超阈值 / 耗时涨幅超阈值 */
    public const REGRESSION = 'regression';

    /** 提升：吞吐涨幅超阈值 / 耗时跌幅超阈值 */
    public const IMPROVED = 'improved';

    /** 阈值以内，视为正常 */
    public const OK = 'ok';

    /**
     * 判定单指标当前值相对基线值的方向。
     *
     * 偏差 deviation 是原始百分比变化（(当前-基线)/基线×100：吞吐跌为负、
     * 耗时涨为正），展示层直接使用；判定在内部按指标方向换算成「对性能
     * 的改善幅度」再比较阈值 T：
     *   - 改善幅度 > T% → IMPROVED；恶化幅度 > T% → REGRESSION；否则 OK。
     *
     * @return array{deviation: float, verdict: self::*}
     */
    public static function judge(string $metric, float|int|string $baseValue, float|int|string $currentValue, float $threshold): array
    {
        $base = (float) $baseValue;
        if (0.0 === $base) {
            return ['deviation' => 0.0, 'verdict' => self::ZERO_BASE];
        }
        $deviation = ((float) $currentValue - $base) / $base * 100.0;
        $improvement = str_ends_with($metric, 'ops_per_sec') ? $deviation : -$deviation;
        $verdict = match (true) {
            $improvement > $threshold => self::IMPROVED,
            $improvement < -$threshold => self::REGRESSION,
            default => self::OK,
        };

        return ['deviation' => $deviation, 'verdict' => $verdict];
    }

    /**
     * 偏差幅度是否落在噪声区间（|偏差| ≤ 3T）：基准数字受机器负载影响大，
     * 区间内的「回归」只建议复跑确认，不必当成实锤。
     */
    public static function isNoise(float $deviation, float $threshold): bool
    {
        return abs($deviation) <= 3 * $threshold;
    }
}
