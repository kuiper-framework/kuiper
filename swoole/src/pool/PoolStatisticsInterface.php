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
 * Interface for pool statistics.
 */
interface PoolStatisticsInterface
{
    /**
     * Gets the number of active connections.
     * Active connections are those currently in use by coroutines.
     */
    public function getActiveConnections(): int;

    /**
     * Gets the number of idle connections in the pool.
     * Idle connections are available in the channel for immediate use.
     */
    public function getIdleConnections(): int;

    /**
     * Gets the number of coroutines waiting for a connection.
     */
    public function getWaitingCoroutines(): int;

    /**
     * Gets the total number of connections created.
     */
    public function getTotalCreated(): int;

    /**
     * Gets the total number of connections destroyed.
     */
    public function getTotalDestroyed(): int;

    /**
     * Gets the average wait time in seconds for acquiring a connection.
     */
    public function getAverageWaitTime(): float;

    /**
     * Gets all statistics as an array.
     *
     * @return array<string, mixed>
     */
    public function getStatistics(): array;
}
