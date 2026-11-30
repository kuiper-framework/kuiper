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

        // HELP and TYPE for connection pool metrics
        $metrics[] = $this->formatHelp('connection_pool_active_connections', 'Number of active connections currently in use');
        $metrics[] = $this->formatType('connection_pool_active_connections', 'gauge');
        $metrics[] = $this->formatMetric('connection_pool_active_connections', $stats['active_connections'] ?? 0, $stats);

        $metrics[] = $this->formatHelp('connection_pool_idle_connections', 'Number of idle connections available in the pool');
        $metrics[] = $this->formatType('connection_pool_idle_connections', 'gauge');
        $metrics[] = $this->formatMetric('connection_pool_idle_connections', $stats['idle_connections'] ?? 0, $stats);

        $metrics[] = $this->formatHelp('connection_pool_waiting_coroutines', 'Number of coroutines waiting for a connection');
        $metrics[] = $this->formatType('connection_pool_waiting_coroutines', 'gauge');
        $metrics[] = $this->formatMetric('connection_pool_waiting_coroutines', $stats['waiting_coroutines'] ?? 0, $stats);

        $metrics[] = $this->formatHelp('connection_pool_total_connections', 'Total number of connections tracked by the pool');
        $metrics[] = $this->formatType('connection_pool_total_connections', 'gauge');
        $metrics[] = $this->formatMetric('connection_pool_total_connections', $stats['total_connections'] ?? 0, $stats);

        $metrics[] = $this->formatHelp('connection_pool_created_total', 'Total number of connections created since pool start');
        $metrics[] = $this->formatType('connection_pool_created_total', 'counter');
        $metrics[] = $this->formatMetric('connection_pool_created_total', $stats['total_created'] ?? 0, $stats);

        $metrics[] = $this->formatHelp('connection_pool_destroyed_total', 'Total number of connections destroyed since pool start');
        $metrics[] = $this->formatType('connection_pool_destroyed_total', 'counter');
        $metrics[] = $this->formatMetric('connection_pool_destroyed_total', $stats['total_destroyed'] ?? 0, $stats);

        $metrics[] = $this->formatHelp('connection_pool_wait_time_seconds', 'Average time in seconds waiting for a connection');
        $metrics[] = $this->formatType('connection_pool_wait_time_seconds', 'gauge');
        $metrics[] = $this->formatMetric('connection_pool_wait_time_seconds', $stats['average_wait_time'] ?? 0.0, $stats);

        $metrics[] = $this->formatHelp('connection_pool_wait_count', 'Total number of waits for connections');
        $metrics[] = $this->formatType('connection_pool_wait_count', 'counter');
        $metrics[] = $this->formatMetric('connection_pool_wait_count', $stats['wait_count'] ?? 0, $stats);

        $metrics[] = $this->formatHelp('connection_pool_max_connections', 'Maximum configured connections for the pool');
        $metrics[] = $this->formatType('connection_pool_max_connections', 'gauge');
        $metrics[] = $this->formatMetric('connection_pool_max_connections', $stats['max_connections'] ?? 0, $stats);

        $metrics[] = $this->formatHelp('connection_pool_min_connections', 'Minimum configured connections for the pool');
        $metrics[] = $this->formatType('connection_pool_min_connections', 'gauge');
        $metrics[] = $this->formatMetric('connection_pool_min_connections', $stats['min_connections'] ?? 0, $stats);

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
