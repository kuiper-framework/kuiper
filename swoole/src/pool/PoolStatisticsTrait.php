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

use kuiper\swoole\coroutine\ChannelInterface;

/**
 * Trait providing pool statistics functionality.
 */
trait PoolStatisticsTrait
{
    /**
     * All created connections tracked by the pool.
     *
     * This array stores ALL connections that have been created, indexed by connection ID.
     * It serves as the master registry for connection lifecycle tracking.
     *
     * @var array<int, ConnectionInterface> array of connection ID => Connection object
     *
     * @see $coroutineConnections for tracking currently-in-use connections per coroutine
     * @see getTotalCreated() for total connection creation statistics
     * @see getTotalDestroyed() for connection destruction statistics
     */
    private array $connections = [];

    /**
     * Connections currently in use by each coroutine.
     *
     * This array tracks which connections are actively being used by which coroutines.
     * It's organized as a two-dimensional array: [coroutine_id => [connections]].
     *
     * This enables:
     * - Tracking active connections per coroutine (for getActiveConnections())
     * - Implementing deferred release mechanism (auto-return connections when coroutine ends)
     * - Supporting multiple connections taken by the same coroutine
     *
     * @var array<int, array<int, ConnectionInterface>> array of coroutine ID => array of Connection objects
     *
     * @see $connections for the global connection registry
     * @see getActiveConnections() which counts entries in this array
     * @see deferReleaseConnection() for the deferred release mechanism
     */
    private array $coroutineConnections = [];

    private int $totalCreated = 0;

    private int $totalDestroyed = 0;

    private float $totalWaitTime = 0.0;

    private int $waitCount = 0;

    /**
     * Gets the channel implementation (must be provided by using class).
     */
    abstract protected function getChannel(): ChannelInterface;

    /**
     * Gets the pool configuration (must be provided by using class).
     */
    abstract protected function getPoolConfig(): PoolConfig;

    /**
     * Gets the pool name (must be provided by using class).
     */
    abstract protected function getPoolName(): string;

    /**
     * {@inheritdoc}
     */
    public function getActiveConnections(): int
    {
        // Count connections taken but not yet returned to channel
        return array_sum(array_map('count', $this->coroutineConnections));
    }

    /**
     * {@inheritdoc}
     */
    public function getIdleConnections(): int
    {
        return $this->getChannel()->size();
    }

    /**
     * {@inheritdoc}
     *
     * 协程模式下等待方阻塞在通道的 pop() 上，
     * Swoole Channel::stats() 的 consumer_num 正是这个数量；
     * 非协程环境（SplQueueChannel）pop 不会阻塞，恒为 0.
     */
    public function getWaitingCoroutines(): int
    {
        return $this->getChannel()->waitingConsumers();
    }

    /**
     * {@inheritdoc}
     */
    public function getTotalCreated(): int
    {
        return $this->totalCreated;
    }

    /**
     * {@inheritdoc}
     */
    public function getTotalDestroyed(): int
    {
        return $this->totalDestroyed;
    }

    /**
     * {@inheritdoc}
     */
    public function getAverageWaitTime(): float
    {
        return $this->waitCount > 0
            ? $this->totalWaitTime / $this->waitCount
            : 0.0;
    }

    /**
     * {@inheritdoc}
     */
    public function getStatistics(): array
    {
        return [
            'pool_name' => $this->getPoolName(),
            'active_connections' => $this->getActiveConnections(),
            'idle_connections' => $this->getIdleConnections(),
            'waiting_coroutines' => $this->getWaitingCoroutines(),
            'total_connections' => count($this->connections),
            'total_created' => $this->totalCreated,
            'total_destroyed' => $this->totalDestroyed,
            'average_wait_time' => $this->getAverageWaitTime(),
            'wait_count' => $this->waitCount,
            'max_connections' => $this->getPoolConfig()->getMaxConnections(),
            'min_connections' => $this->getPoolConfig()->getMinConnections(),
        ];
    }

    /**
     * Records connection wait time for statistics.
     */
    protected function recordWaitTime(float $waitTime): void
    {
        $this->totalWaitTime += $waitTime;
        ++$this->waitCount;
    }

    /**
     * Records a connection creation event.
     */
    protected function recordConnectionCreate(ConnectionInterface $connection): void
    {
        $this->connections[$connection->getId()] = $connection;
        ++$this->totalCreated;
    }

    /**
     * Records a connection destruction event.
     */
    protected function recordConnectionDestroy(ConnectionInterface $connection): void
    {
        $id = $connection->getId();
        unset($this->connections[$id]);

        ++$this->totalDestroyed;
    }

    /**
     * Gets all connections array for internal use.
     *
     * @return ConnectionInterface[]
     */
    protected function getConnectionsArray(): array
    {
        return $this->connections;
    }

    /**
     * 记录协程借出的连接（延迟归还机制的状态存储）.
     */
    protected function addToCoroutine(int $coroutineId, ConnectionInterface $connection): void
    {
        $this->coroutineConnections[$coroutineId][] = $connection;
    }

    /**
     * 从协程借出表中按 resource 身份摘除连接.
     */
    protected function removeFromCoroutine(int $coroutineId, mixed $resource): ?ConnectionInterface
    {
        foreach ($this->coroutineConnections[$coroutineId] ?? [] as $i => $conn) {
            if ($conn->getResource() === $resource) {
                unset($this->coroutineConnections[$coroutineId][$i]);
                $this->coroutineConnections[$coroutineId] = array_values($this->coroutineConnections[$coroutineId]);

                return $conn;
            }
        }

        return null;
    }

    /**
     * 取出并清空协程借出的全部连接（协程结束时延迟归还）.
     *
     * @return ConnectionInterface[]
     */
    protected function takeCoroutineConnections(int $coroutineId): array
    {
        $connections = $this->coroutineConnections[$coroutineId] ?? [];
        unset($this->coroutineConnections[$coroutineId]);

        return $connections;
    }

    protected function hasCoroutineConnections(int $coroutineId): bool
    {
        return !empty($this->coroutineConnections[$coroutineId]);
    }

    /**
     * Clears all connections array (used when closing pool).
     */
    protected function clearConnections(): void
    {
        $this->connections = [];
    }
}
