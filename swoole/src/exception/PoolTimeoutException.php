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

namespace kuiper\swoole\exception;

use kuiper\swoole\pool\PoolInterface;

/**
 * Exception thrown when connection pool timeout occurs.
 */
class PoolTimeoutException extends PoolException
{
    public function __construct(
        PoolInterface $pool,
        private readonly float $timeout,
    ) {
        $stats = $pool instanceof \kuiper\swoole\pool\PoolStatisticsInterface
            ? $pool->getStatistics()
            : [];

        $message = sprintf(
            'Connection pool "%s" timeout after %.2fs',
            $pool->getName(),
            $timeout
        );

        if (!empty($stats)) {
            $message .= sprintf(
                '. Active: %d, Idle: %d, Waiting: %d, Max: %d, Avg wait: %.4fs',
                is_numeric($stats['active_connections'] ?? null) ? (int) $stats['active_connections'] : 0,
                is_numeric($stats['idle_connections'] ?? null) ? (int) $stats['idle_connections'] : 0,
                is_numeric($stats['waiting_coroutines'] ?? null) ? (int) $stats['waiting_coroutines'] : 0,
                is_numeric($stats['max_connections'] ?? null) ? (int) $stats['max_connections'] : 0,
                is_numeric($stats['average_wait_time'] ?? null) ? (float) $stats['average_wait_time'] : 0.0
            );
        }

        parent::__construct($message);
    }

    public function getTimeout(): float
    {
        return $this->timeout;
    }
}
