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

namespace kuiper\swoole\pool;

/**
 * Exporter for Prometheus metrics format.
 * Converts pool statistics to Prometheus text format.
 */
class PrometheusMetricsExporter
{
    /**
     * 指标规格表：[指标名, 类型, 帮助文本, 统计键].
     *
     * 新增指标只需追加一行。
     */
    private const METRIC_SPECS = [
        ['connection_pool_active_connections', 'gauge', 'Number of active connections currently in use', 'active_connections'],
        ['connection_pool_idle_connections', 'gauge', 'Number of idle connections available in the pool', 'idle_connections'],
        ['connection_pool_waiting_coroutines', 'gauge', 'Number of coroutines waiting for a connection', 'waiting_coroutines'],
        ['connection_pool_total_connections', 'gauge', 'Total number of connections tracked by the pool', 'total_connections'],
        ['connection_pool_created_total', 'counter', 'Total number of connections created since pool start', 'total_created'],
        ['connection_pool_destroyed_total', 'counter', 'Total number of connections destroyed since pool start', 'total_destroyed'],
        ['connection_pool_wait_time_seconds', 'gauge', 'Average time in seconds waiting for a connection', 'average_wait_time'],
        ['connection_pool_wait_count', 'counter', 'Total number of waits for connections', 'wait_count'],
        ['connection_pool_max_connections', 'gauge', 'Maximum configured connections for the pool', 'max_connections'],
        ['connection_pool_min_connections', 'gauge', 'Minimum configured connections for the pool', 'min_connections'],
    ];

    /**
     * Exports pool statistics as Prometheus metrics.
     *
     * @param PoolInterface $pool The pool to export metrics from
     *
     * @return string Prometheus metrics in text format
     */
    public function exportPoolMetrics(PoolInterface $pool): string
    {
        if (!$pool instanceof PoolStatisticsInterface) {
            return '';
        }

        $stats = $pool->getStatistics();
        $metrics = [];

        foreach (self::METRIC_SPECS as [$metric, $type, $help, $statKey]) {
            $metrics[] = $this->formatHelp($metric, $help);
            $metrics[] = $this->formatType($metric, $type);
            $metrics[] = $this->formatMetric($metric, $stats[$statKey] ?? 0, $stats);
        }

        return implode("\n", $metrics);
    }

    /**
     * Formats a HELP line for a metric.
     */
    private function formatHelp(string $metric, string $help): string
    {
        return sprintf('# HELP %s %s', $metric, $help);
    }

    /**
     * Formats a TYPE line for a metric.
     */
    private function formatType(string $metric, string $type): string
    {
        return sprintf('# TYPE %s %s', $metric, $type);
    }

    /**
     * Formats a metric line with labels and value.
     *
     * @param string               $metric Metric name
     * @param mixed                $value  Metric value
     * @param array<string, mixed> $stats  Stats for label values
     *
     * @return string Formatted metric line
     */
    private function formatMetric(string $metric, mixed $value, array $stats): string
    {
        if (!is_numeric($value)) {
            $value = 0;
        }
        $poolName = $stats['pool_name'] ?? 'unknown';
        $labels = [
            'pool' => is_scalar($poolName) ? (string) $poolName : 'unknown',
        ];

        $labelStr = $this->formatLabels($labels);

        return sprintf('%s%s %s', $metric, $labelStr, $value);
    }

    /**
     * Formats labels for a metric line.
     *
     * @param array<string, string> $labels Label key-value pairs
     *
     * @return string Formatted labels string
     */
    private function formatLabels(array $labels): string
    {
        if (empty($labels)) {
            return '';
        }

        $pairs = [];
        foreach ($labels as $key => $value) {
            $pairs[] = sprintf('%s="%s"', $key, $value);
        }

        return '{'.implode(',', $pairs).'}';
    }
}
