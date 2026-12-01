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

use kuiper\swoole\concurrency\ConcurrencyFactory;
use kuiper\swoole\concurrency\CounterInterface;
use kuiper\swoole\coroutine\Channel;
use kuiper\swoole\coroutine\ChannelInterface;
use kuiper\swoole\coroutine\Coroutine;
use kuiper\swoole\coroutine\SplQueueChannel;
use kuiper\swoole\exception\ConnectionException;
use kuiper\swoole\exception\PoolClosedException;
use kuiper\swoole\exception\PoolInitializationException;
use kuiper\swoole\exception\PoolTimeoutException;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\NullLogger;

class DefaultConnectionPool implements PoolInterface, PoolStatisticsInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;
    use PoolStatisticsTrait;

    protected const TAG = '['.__CLASS__.'] ';

    /**
     * @var callable|null
     */
    private $connectionFactory;

    private readonly ChannelInterface $channel;

    /**
     * 活跃连接计数（原子）：限流"新建连接"名额，与通道空闲计数相互独立.
     */
    private readonly CounterInterface $activeConnectionCount;

    private int $nextConnectionId = 0;

    /**
     * Pool constructor.
     */
    public function __construct(
        private readonly string $poolName,
        callable $connectionFactory,
        private readonly PoolConfig $poolConfig,
    ) {
        $this->connectionFactory = $connectionFactory;
        // Use SplQueueChannel for non-coroutine environment, Channel for coroutine environment
        if (Coroutine::isEnabled()) {
            $this->channel = new Channel($this->poolConfig->getMaxConnections());
        } else {
            $this->channel = new SplQueueChannel();
        }
        $this->setLogger(new NullLogger());

        // 活跃连接数的原子计数器，为创建连接限流提供 check-and-reserve 语义
        $this->activeConnectionCount = ConcurrencyFactory::createCounter(0);

        // Pre-create minimum connections
        $this->initializeConnections();
    }

    protected function getChannel(): ChannelInterface
    {
        return $this->channel;
    }

    protected function getPoolConfig(): PoolConfig
    {
        return $this->poolConfig;
    }

    protected function getPoolName(): string
    {
        return $this->poolName;
    }

    /**
     * @var PoolLifecycleListenerInterface[]
     */
    private array $lifecycleListeners = [];

    public function close(): void
    {
        $connectionCount = count($this->getConnectionsArray());

        // Close all active connections
        foreach ($this->getConnectionsArray() as $connection) {
            try {
                $connection->close();
                $this->unregisterConnection($connection);
            } catch (\Throwable $e) {
                $this->logger?->warning(self::TAG.sprintf('Failed to close connection: %s', $e->getMessage()), [
                    'pool' => $this->poolName,
                    'connection_id' => $connection->getId(),
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->clearConnections();
        unset($this->connectionFactory);

        $this->logger?->info(self::TAG.sprintf('Pool closed, released %d connections', $connectionCount));

        // Notify lifecycle listeners
        $this->notifyPoolClose();
    }

    /**
     * {@inheritDoc}
     */
    public function take(): mixed
    {
        $this->ensurePoolOpen();
        $this->checkConnectionLeak();

        $connection = $this->getConnectionFromPool();
        $connection = $this->validateAndRefreshConnection($connection);

        return $this->deferReleaseConnection($connection);
    }

    /**
     * Ensures the pool is open and ready to serve connections.
     *
     * @throws PoolClosedException
     */
    private function ensurePoolOpen(): void
    {
        if (!isset($this->connectionFactory)) {
            throw new PoolClosedException();
        }
    }

    /**
     * Checks for potential connection leaks.
     */
    private function checkConnectionLeak(): void
    {
        $totalConnections = count($this->getConnectionsArray());
        $leakThreshold = (int) ($this->poolConfig->getMaxConnections() * 1.5);

        if ($totalConnections > $leakThreshold) {
            $this->logger?->warning(self::TAG.'Potential connection leak detected', [
                'pool' => $this->poolName,
                'current_connections' => $totalConnections,
                'max_connections' => $this->poolConfig->getMaxConnections(),
                'active_connections' => $this->getActiveConnections(),
                'idle_connections' => $this->getIdleConnections(),
            ]);
        }
    }

    /**
     * Gets a connection from the pool (handles fast path and timeout).
     */
    private function getConnectionFromPool(): ConnectionInterface
    {
        // 空闲优先只是启发式：名额申请是原子的，协程并发下不会超限创建
        if (0 === $this->channel->size() && $this->tryAcquireConnectionSlot()) {
            try {
                return $this->createConnection();
            } catch (\Throwable $e) {
                $this->releaseConnectionSlot();

                throw $e;
            }
        }

        // Pop from channel with timeout
        return $this->popConnectionWithTimeout();
    }

    /**
     * 原子申请一个"新建连接"名额.
     *
     * 旧实现用 size()+count() 做快速路径检查，检查与创建之间没有原子性，
     * 多个协程可同时通过检查并各自创建连接，导致活跃连接超过 maxConnections。
     */
    private function tryAcquireConnectionSlot(): bool
    {
        if ($this->activeConnectionCount->add(1) > $this->poolConfig->getMaxConnections()) {
            $this->releaseConnectionSlot();

            return false;
        }

        return true;
    }

    /**
     * 释放一个"新建连接"名额（与 tryAcquireConnectionSlot 配对）.
     */
    private function releaseConnectionSlot(): void
    {
        $this->activeConnectionCount->add(-1);
    }

    /**
     * Pops a connection from the channel with timeout.
     *
     * @throws PoolTimeoutException
     */
    private function popConnectionWithTimeout(): ConnectionInterface
    {
        $startTime = microtime(true);
        $connection = $this->channel->pop($this->poolConfig->getWaitTimeout());

        $waitTime = microtime(true) - $startTime;
        $this->recordWaitTime($waitTime);

        if (false === $connection) {
            $this->logPoolTimeout();
            throw new PoolTimeoutException($this, $this->poolConfig->getWaitTimeout());
        }
        if (!$connection instanceof ConnectionInterface) {
            throw new PoolTimeoutException($this, $this->poolConfig->getWaitTimeout());
        }

        return $connection;
    }

    /**
     * Logs connection pool timeout with detailed context.
     */
    private function logPoolTimeout(): void
    {
        $this->logger?->warning(self::TAG.'Connection pool timeout', [
            'pool' => $this->poolName,
            'max_connections' => $this->poolConfig->getMaxConnections(),
            'active_connections' => $this->getActiveConnections(),
            'idle_connections' => $this->getIdleConnections(),
            'waiting_coroutines' => $this->getWaitingCoroutines(),
            'wait_timeout' => $this->poolConfig->getWaitTimeout(),
            'average_wait_time' => $this->getAverageWaitTime(),
        ]);
    }

    /**
     * Validates connection and refreshes if needed (handles aged and unhealthy connections).
     */
    private function validateAndRefreshConnection(ConnectionInterface $connection): ConnectionInterface
    {
        if ($this->shouldReplaceConnection($connection)) {
            $connection = $this->replaceConnection($connection);
        }

        return $connection;
    }

    /**
     * Determines if a connection should be replaced.
     */
    private function shouldReplaceConnection(ConnectionInterface $connection): bool
    {
        return $this->isConnectionAged($connection)
            || $this->isConnectionUnhealthy($connection);
    }

    /**
     * Checks if a connection is aged.
     */
    private function isConnectionAged(ConnectionInterface $connection): bool
    {
        return $this->poolConfig->getAgedTimeout() > 0
            && $connection->getCreatedAt() + $this->poolConfig->getAgedTimeout() < time();
    }

    /**
     * Checks if a connection is unhealthy.
     */
    private function isConnectionUnhealthy(ConnectionInterface $connection): bool
    {
        $healthCheck = $this->poolConfig->getHealthCheck();

        return null !== $healthCheck
            && !$healthCheck->isHealthy($connection->getResource());
    }

    /**
     * Replaces an old or unhealthy connection with a new one.
     */
    private function replaceConnection(ConnectionInterface $oldConnection): ConnectionInterface
    {
        $reason = $this->isConnectionAged($oldConnection) ? 'aged' : 'unhealthy';

        $this->logger?->info(self::TAG.sprintf(
            'Replacing %s connection %s#%d',
            $reason,
            $this->poolName,
            $oldConnection->getId()
        ));

        // 先注销旧连接：释放限流名额，并让 total_destroyed 与 total_created 自洽
        // （原先旧连接的销毁从未计数，统计长期漂移）
        $this->closeConnectionQuietly($oldConnection, 'replace '.$reason);
        $this->unregisterConnection($oldConnection);

        // 旧名额刚释放，理论上必然成功；防御性兜底保持计数平衡
        if (!$this->tryAcquireConnectionSlot()) {
            throw new \RuntimeException(sprintf('Cannot replace connection: pool "%s" has reached max connections (%d)', $this->poolName, $this->poolConfig->getMaxConnections()));
        }

        try {
            return $this->createConnection($oldConnection->getId());
        } catch (\Throwable $e) {
            $this->releaseConnectionSlot();

            throw $e;
        }
    }

    /**
     * {@inheritDoc}
     */
    public function release(mixed $connection): void
    {
        $coroutineId = $this->getCoroutineId();
        $coroutineConnections = $this->getCoroutineConnectionsArray();
        if (isset($coroutineConnections[$coroutineId])) {
            foreach ($coroutineConnections[$coroutineId] as $i => $conn) {
                if ($conn->getResource() === $connection) {
                    unset($coroutineConnections[$coroutineId][$i]);
                    $coroutineConnections[$coroutineId] = array_values($coroutineConnections[$coroutineId]);
                    $this->setCoroutineConnectionsArray($coroutineConnections);
                    $this->returnConnectionToChannel($conn);
                    $this->notifyConnectionRelease($conn);

                    return;
                }
            }
        }
    }

    public function discard(mixed $connection): void
    {
        $coroutineId = $this->getCoroutineId();
        $coroutineConnections = $this->getCoroutineConnectionsArray();
        if (isset($coroutineConnections[$coroutineId])) {
            foreach ($coroutineConnections[$coroutineId] as $i => $conn) {
                if ($conn->getResource() === $connection) {
                    unset($coroutineConnections[$coroutineId][$i]);
                    $coroutineConnections[$coroutineId] = array_values($coroutineConnections[$coroutineId]);
                    $this->setCoroutineConnectionsArray($coroutineConnections);
                    $this->closeConnectionQuietly($conn, 'discard');
                    $this->unregisterConnection($conn);
                    $this->logger?->warning(self::TAG.'Connection discarded', [
                        'pool' => $this->poolName,
                        'connection_id' => $conn->getId(),
                    ]);

                    return;
                }
            }
        }
        // 借出表中找不到对应连接时无法定位 Connection 对象（只有裸 resource），
        // 也就无法关闭底层资源，这里只能记录告警留痕
        $this->logger?->warning(self::TAG.'Discarded connection not in coroutine list', [
            'pool' => $this->poolName,
        ]);
    }

    /**
     * @return array<mixed>
     */
    public function getConnections(): array
    {
        $list = [];
        foreach ($this->getConnectionsArray() as $conn) {
            $list[] = $conn->getResource();
        }

        return $list;
    }

    private function deferReleaseConnection(ConnectionInterface $connection): mixed
    {
        $coroutineId = $this->getCoroutineId();
        $coroutineConnections = $this->getCoroutineConnectionsArray();
        if (!isset($coroutineConnections[$coroutineId])) {
            Coroutine::defer(function () use ($coroutineId): void {
                $coroutineConnections = $this->getCoroutineConnectionsArray();
                if (!empty($coroutineConnections[$coroutineId])) {
                    foreach ($coroutineConnections[$coroutineId] as $conn) {
                        $this->returnConnectionToChannel($conn);
                    }
                }
                unset($coroutineConnections[$coroutineId]);
                $this->setCoroutineConnectionsArray($coroutineConnections);
            });
        }
        $coroutineConnections[$coroutineId][] = $connection;
        $this->setCoroutineConnectionsArray($coroutineConnections);

        return $connection->getResource();
    }

    /**
     * {@inheritDoc}
     */
    public function getName(): string
    {
        return $this->poolName;
    }

    private function createConnection(?int $id = null): Connection
    {
        $id ??= $this->getNextConnectionId();

        try {
            $resource = $this->createConnectionResource($id);
            $connection = $this->buildConnection($id, $resource);
            $this->warmupConnection($connection);

            return $connection;
        } catch (\Throwable $e) {
            $this->handleConnectionCreationFailure($id, $resource ?? null, $e);
            throw ConnectionException::factoryFailed($this->poolName, $id, $e);
        }
    }

    /**
     * Calls the connection factory to create a resource.
     *
     * @return mixed the created resource
     *
     * @throws \RuntimeException if factory returns null
     */
    private function createConnectionResource(int $id): mixed
    {
        $this->logger?->debug(self::TAG.sprintf('Creating connection %s#%d', $this->poolName, $id));

        $resource = null;
        $factory = $this->connectionFactory;
        if (null === $factory) {
            throw new \RuntimeException('connection factory is not available');
        }
        try {
            $ret = \call_user_func_array($factory, [$id, &$resource]);

            // @phpstan-ignore isset.variable
            if (!isset($resource)) {
                $resource = $ret;
            }
        } catch (\Throwable $e) {
            // 工厂可能已通过引用赋值建立了连接才抛错，此时必须清理，避免底层句柄泄漏
            $this->cleanupFailedResource($resource, $id);

            throw $e;
        }

        $this->validateConnectionResource($resource);

        return $resource;
    }

    /**
     * Validates the connection resource.
     *
     * @param mixed $resource the resource to validate
     *
     * @throws \RuntimeException if resource is null
     */
    private function validateConnectionResource(mixed $resource): void
    {
        if (!isset($resource)) {
            throw new \RuntimeException('Connection factory returned null resource');
        }
    }

    /**
     * Builds a connection object and records statistics.
     */
    private function buildConnection(int $id, mixed $resource): Connection
    {
        $connection = new Connection($id, $resource);

        $this->recordConnectionCreate($connection);
        $this->notifyConnectionCreate($connection);

        $this->logger?->info(self::TAG.sprintf(
            'Connection created %s#%d, total: %d',
            $this->poolName,
            $id,
            count($this->getConnectionsArray())
        ));

        return $connection;
    }

    /**
     * Warms up the connection if warmup is configured.
     */
    private function warmupConnection(Connection $connection): void
    {
        $warmup = $this->poolConfig->getWarmup();

        if (null === $warmup) {
            return;
        }

        try {
            $warmup->warmup($connection->getResource());

            $this->logger?->debug(self::TAG.sprintf(
                'Connection warmed up %s#%d',
                $this->poolName,
                $connection->getId()
            ));
        } catch (\Throwable $e) {
            $this->logger?->warning(self::TAG.sprintf(
                'Failed to warm up connection %s#%d: %s',
                $this->poolName,
                $connection->getId(),
                $e->getMessage()
            ), [
                'pool' => $this->poolName,
                'connection_id' => $connection->getId(),
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            // Warmup failure is not critical, log and continue
        }
    }

    /**
     * Handles connection creation failure by cleaning up resources.
     *
     * @param int        $id       the connection ID
     * @param mixed      $resource the resource that was being created (may be null)
     * @param \Throwable $e        the throwable that occurred
     */
    private function handleConnectionCreationFailure(int $id, mixed $resource, \Throwable $e): void
    {
        if (!isset($resource) || !\is_object($resource)) {
            return;
        }

        $this->cleanupFailedResource($resource, $id);
    }

    /**
     * Cleans up a failed connection resource.
     *
     * @param object|null $resource the resource to cleanup
     * @param int         $id       the connection ID
     */
    private function cleanupFailedResource(mixed $resource, int $id): void
    {
        if (!\is_object($resource) || !\method_exists($resource, 'close')) {
            return;
        }

        try {
            $resource->close();
        } catch (\Throwable $cleanupError) {
            $this->logger?->warning(self::TAG.sprintf(
                'Failed to cleanup resource after creation failure: %s',
                $cleanupError->getMessage()
            ), [
                'pool' => $this->poolName,
                'connection_id' => $id,
                'error' => $cleanupError->getMessage(),
            ]);
        }
    }

    private function getNextConnectionId(): int
    {
        return ++$this->nextConnectionId;
    }

    /**
     * Initialize the pool with minimum connections.
     * This method is called in the constructor to pre-create connections.
     */
    private function initializeConnections(): void
    {
        $min = $this->poolConfig->getMinConnections();

        if ($min <= 0) {
            return;
        }

        $this->logger?->info(self::TAG.sprintf(
            'Initializing pool %s with %d connections',
            $this->poolName,
            $min
        ));

        for ($i = 0; $i < $min; ++$i) {
            if (!$this->tryAcquireConnectionSlot()) {
                throw new PoolInitializationException(sprintf('Failed to initialize pool "%s": max connections (%d) reached', $this->poolName, $this->poolConfig->getMaxConnections()));
            }
            try {
                $connection = $this->createConnection();
            } catch (\Throwable $e) {
                $this->releaseConnectionSlot();

                $this->logger?->error(self::TAG.sprintf(
                    'Failed to pre-create connection %s#%d: %s',
                    $this->poolName,
                    $i,
                    $e->getMessage()
                ), [
                    'pool' => $this->poolName,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);

                // Re-throw to prevent pool initialization with insufficient connections
                throw new PoolInitializationException(sprintf('Failed to initialize pool "%s": %s', $this->poolName, $e->getMessage()), previous: $e);
            }
            $this->returnConnectionToChannel($connection);

            $this->logger?->debug(self::TAG.sprintf(
                'Pre-created connection %s#%d',
                $this->poolName,
                $connection->getId()
            ));
        }

        $this->logger?->info(self::TAG.sprintf(
            'Pool %s initialized with %d connections',
            $this->poolName,
            $min
        ));

        // Notify lifecycle listeners
        $this->notifyPoolInitialize();
    }

    /**
     * 关闭连接，close 失败只记录告警不抛出.
     *
     * discard/replace 路径上连接已被判定为不可复用，关闭失败不能阻断
     * 后续的注销与统计计数。
     */
    private function closeConnectionQuietly(ConnectionInterface $connection, string $context): void
    {
        try {
            $connection->close();
        } catch (\Throwable $e) {
            $this->logger?->warning(self::TAG.sprintf('Failed to close connection (%s): %s', $context, $e->getMessage()), [
                'pool' => $this->poolName,
                'connection_id' => $connection->getId(),
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    /**
     * 从连接注册表注销连接并更新统计，不负责关闭底层资源.
     *
     * 关闭动作由调用方根据上下文决定（discard/replace/close 路径各不相同）。
     */
    private function unregisterConnection(ConnectionInterface $connection): void
    {
        // 与创建路径的名额预留配对，保持限流计数平衡
        $this->releaseConnectionSlot();
        $id = $connection->getId();
        $this->recordConnectionDestroy($connection);

        $this->logger?->debug(self::TAG.'Connection cleaned up', [
            'pool' => $this->poolName,
            'connection_id' => $id,
            'active_connections' => count($this->getConnectionsArray()),
        ]);

        // Notify lifecycle listeners
        $this->notifyConnectionDestroy($connection);
    }

    /**
     * 把连接归还到通道，push 失败时关闭连接避免泄漏.
     *
     * Swoole Channel::push() 在缓冲区满且无超时会永久挂起当前协程（死锁），
     * 因此必须显式传超时；push 返回 false（超时/失败）时连接无法归还，
     * 只能关闭并从注册表注销。
     */
    private function returnConnectionToChannel(ConnectionInterface $connection): void
    {
        if ($this->channel->push($connection, $this->poolConfig->getWaitTimeout())) {
            return;
        }

        $this->logger?->warning(self::TAG.'Failed to return connection to channel, closing it', [
            'pool' => $this->poolName,
            'connection_id' => $connection->getId(),
            'max_connections' => $this->poolConfig->getMaxConnections(),
            'wait_timeout' => $this->poolConfig->getWaitTimeout(),
        ]);
        $this->closeConnectionQuietly($connection, 'channel push timeout');
        $this->unregisterConnection($connection);
    }

    private function getCoroutineId(): int
    {
        return Coroutine::isEnabled() ? Coroutine::getCoroutineId() : (int) getmypid();
    }

    /**
     * Adds a lifecycle listener to the pool.
     */
    public function addLifecycleListener(PoolLifecycleListenerInterface $listener): void
    {
        $this->lifecycleListeners[] = $listener;
    }

    /**
     * Removes all lifecycle listeners from the pool.
     */
    public function clearLifecycleListeners(): void
    {
        $this->lifecycleListeners = [];
    }

    /**
     * Notifies listeners that the pool has been initialized.
     */
    private function notifyPoolInitialize(): void
    {
        $this->notifyListeners('onPoolInitialize', [$this]);
    }

    /**
     * Notifies listeners that the pool is closing.
     */
    private function notifyPoolClose(): void
    {
        $this->notifyListeners('onPoolClose', [$this]);
    }

    /**
     * Notifies listeners that a connection has been created.
     */
    private function notifyConnectionCreate(ConnectionInterface $connection): void
    {
        $this->notifyListeners('onConnectionCreate', [$connection]);
    }

    /**
     * Notifies listeners that a connection is about to be released.
     */
    private function notifyConnectionRelease(ConnectionInterface $connection): void
    {
        $this->notifyListeners('onConnectionRelease', [$connection]);
    }

    /**
     * Notifies listeners that a connection is about to be destroyed.
     */
    private function notifyConnectionDestroy(ConnectionInterface $connection): void
    {
        $this->notifyListeners('onConnectionDestroy', [$connection]);
    }

    /**
     * Notifies all lifecycle listeners with error handling.
     *
     * @param string       $method the listener method to call
     * @param array<mixed> $args   the arguments to pass to the listener method
     */
    private function notifyListeners(string $method, array $args = []): void
    {
        foreach ($this->lifecycleListeners as $listener) {
            try {
                $listener->$method(...$args);
            } catch (\Throwable $e) {
                $this->logListenerError($method, $e, $args);
            }
        }
    }

    /**
     * Logs lifecycle listener error with context.
     *
     * @param string       $method the method being called
     * @param \Throwable   $e      the throwable that occurred
     * @param array<mixed> $args   the arguments passed to the method
     */
    private function logListenerError(string $method, \Throwable $e, array $args): void
    {
        $context = [
            'pool' => $this->poolName,
            'error' => $e->getMessage(),
            'trace' => $e->getTraceAsString(),
        ];

        // Add connection_id if the first argument is a ConnectionInterface
        if (!empty($args) && $args[0] instanceof ConnectionInterface) {
            $context['connection_id'] = $args[0]->getId();
        }

        $this->logger?->error(
            self::TAG.'Lifecycle listener error in '.$method,
            $context
        );
    }
}
