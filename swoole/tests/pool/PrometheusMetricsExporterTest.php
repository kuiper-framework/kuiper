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

use kuiper\swoole\pool\PoolInterface;
use kuiper\swoole\pool\PoolStatisticsInterface;
use kuiper\swoole\pool\PrometheusMetricsExporter;
use PHPUnit\Framework\TestCase;

/**
 * PrometheusMetricsExporter：指标名与值的输出格式（Prometheus 文本格式）.
 */
class PrometheusMetricsExporterTest extends TestCase
{
    public function testExportsEveryMetricWithHelpTypeAndValue(): void
    {
        $output = (new PrometheusMetricsExporter())->exportPoolMetrics($this->createPool([
            'pool_name' => 'demo-pool',
            'active_connections' => 3,
            'idle_connections' => 5,
            'waiting_coroutines' => 0,
            'total_connections' => 8,
            'total_created' => 7,
            'total_destroyed' => 2,
            'average_wait_time' => 0.25,
            'wait_count' => 4,
            'max_connections' => 10,
            'min_connections' => 1,
        ]));

        $expected = <<<'TXT'
            # HELP connection_pool_active_connections Number of active connections currently in use
            # TYPE connection_pool_active_connections gauge
            connection_pool_active_connections{pool="demo-pool"} 3
            # HELP connection_pool_idle_connections Number of idle connections available in the pool
            # TYPE connection_pool_idle_connections gauge
            connection_pool_idle_connections{pool="demo-pool"} 5
            # HELP connection_pool_waiting_coroutines Number of coroutines waiting for a connection
            # TYPE connection_pool_waiting_coroutines gauge
            connection_pool_waiting_coroutines{pool="demo-pool"} 0
            # HELP connection_pool_total_connections Total number of connections tracked by the pool
            # TYPE connection_pool_total_connections gauge
            connection_pool_total_connections{pool="demo-pool"} 8
            # HELP connection_pool_created_total Total number of connections created since pool start
            # TYPE connection_pool_created_total counter
            connection_pool_created_total{pool="demo-pool"} 7
            # HELP connection_pool_destroyed_total Total number of connections destroyed since pool start
            # TYPE connection_pool_destroyed_total counter
            connection_pool_destroyed_total{pool="demo-pool"} 2
            # HELP connection_pool_wait_time_seconds Average time in seconds waiting for a connection
            # TYPE connection_pool_wait_time_seconds gauge
            connection_pool_wait_time_seconds{pool="demo-pool"} 0.25
            # HELP connection_pool_wait_count Total number of waits for connections
            # TYPE connection_pool_wait_count counter
            connection_pool_wait_count{pool="demo-pool"} 4
            # HELP connection_pool_max_connections Maximum configured connections for the pool
            # TYPE connection_pool_max_connections gauge
            connection_pool_max_connections{pool="demo-pool"} 10
            # HELP connection_pool_min_connections Minimum configured connections for the pool
            # TYPE connection_pool_min_connections gauge
            connection_pool_min_connections{pool="demo-pool"} 1
            TXT;

        $this->assertSame($expected, $output);
    }

    public function testReturnsEmptyStringForPoolWithoutStatistics(): void
    {
        $pool = new class implements PoolInterface {
            public function take(): mixed
            {
                return null;
            }

            public function release(mixed $connection): void
            {
            }

            public function discard(mixed $connection): void
            {
            }

            public function close(): void
            {
            }

            public function getName(): string
            {
                return 'plain-pool';
            }
        };

        $this->assertSame('', (new PrometheusMetricsExporter())->exportPoolMetrics($pool));
    }

    public function testMissingStatisticsFallBackToZero(): void
    {
        $pool = $this->createPool(['pool_name' => 'sparse-pool']);

        $output = (new PrometheusMetricsExporter())->exportPoolMetrics($pool);

        $this->assertStringContainsString('connection_pool_active_connections{pool="sparse-pool"} 0', $output);
        $this->assertStringContainsString('connection_pool_max_connections{pool="sparse-pool"} 0', $output);
        $this->assertStringContainsString('connection_pool_created_total{pool="sparse-pool"} 0', $output);
    }

    public function testUnknownPoolNameFallsBackToUnknownLabel(): void
    {
        $pool = $this->createPool([]);

        $output = (new PrometheusMetricsExporter())->exportPoolMetrics($pool);

        $this->assertStringContainsString('connection_pool_active_connections{pool="unknown"} 0', $output);
    }

    public function testNonNumericValueIsExportedAsZero(): void
    {
        $pool = $this->createPool(['pool_name' => 'demo-pool', 'active_connections' => 'not-a-number']);

        $output = (new PrometheusMetricsExporter())->exportPoolMetrics($pool);

        $this->assertStringContainsString('connection_pool_active_connections{pool="demo-pool"} 0', $output);
    }

    /**
     * @param array<string, mixed> $statistics
     */
    private function createPool(array $statistics): PoolInterface&PoolStatisticsInterface
    {
        return new class($statistics) implements PoolInterface, PoolStatisticsInterface {
            /**
             * @param array<string, mixed> $statistics
             */
            public function __construct(private readonly array $statistics)
            {
            }

            public function take(): mixed
            {
                return null;
            }

            public function release(mixed $connection): void
            {
            }

            public function discard(mixed $connection): void
            {
            }

            public function close(): void
            {
            }

            public function getName(): string
            {
                return (string) ($this->statistics['pool_name'] ?? 'unknown');
            }

            public function getActiveConnections(): int
            {
                return (int) ($this->statistics['active_connections'] ?? 0);
            }

            public function getIdleConnections(): int
            {
                return (int) ($this->statistics['idle_connections'] ?? 0);
            }

            public function getWaitingCoroutines(): int
            {
                return (int) ($this->statistics['waiting_coroutines'] ?? 0);
            }

            public function getTotalCreated(): int
            {
                return (int) ($this->statistics['total_created'] ?? 0);
            }

            public function getTotalDestroyed(): int
            {
                return (int) ($this->statistics['total_destroyed'] ?? 0);
            }

            public function getAverageWaitTime(): float
            {
                return (float) ($this->statistics['average_wait_time'] ?? 0.0);
            }

            public function getStatistics(): array
            {
                return $this->statistics;
            }
        };
    }
}
