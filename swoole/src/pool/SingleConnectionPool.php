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
use kuiper\swoole\concurrency\LockInterface;
use kuiper\swoole\exception\ConnectionException;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\NullLogger;

class SingleConnectionPool implements PoolInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;

    protected const TAG = '['.__CLASS__.'] ';

    /**
     * @var callable|null
     */
    private $connectionFactory;

    private ?ConnectionInterface $connection = null;

    private CounterInterface $connectionIdCounter;

    private LockInterface $lock;

    /**
     * SingleConnectionPool constructor.
     */
    public function __construct(
        private readonly string $poolName,
        callable $connectionFactory,
        private readonly PoolConfig $poolConfig,
        ?CounterInterface $connectionIdCounter = null,
        ?LockInterface $lock = null,
    ) {
        $this->connectionIdCounter = $connectionIdCounter ?? ConcurrencyFactory::createCounter(0);
        $this->lock = $lock ?? ConcurrencyFactory::createLock();
        $this->connectionFactory = $connectionFactory;
        $this->setLogger(new NullLogger());
    }

    /**
     * Checks if the current connection is aged and should be closed.
     */
    private function isConnectionAged(): bool
    {
        return $this->poolConfig->getAgedTimeout() > 0
            && isset($this->connection)
            && $this->connection->getCreatedAt() + $this->poolConfig->getAgedTimeout() < time();
    }

    /**
     * Closes the connection if it is aged.
     */
    private function closeAgedConnection(): void
    {
        if (null !== $this->connection && $this->isConnectionAged()) {
            $connectionId = $this->connection->getId();
            $this->connection->close();
            unset($this->connection);
            $this->logger?->info(static::TAG.'close aged connection', ['pool' => $this->poolName, 'id' => $connectionId]);
        }
    }

    /**
     * {@inheritdoc}
     */
    public function take(): mixed
    {
        // First check: if connection exists and is not aged, return it
        if (isset($this->connection)) {
            if ($this->isConnectionAged()) {
                $this->closeAgedConnection();
            } else {
                return $this->connection->getResource();
            }
        }

        // Use mutex lock to protect connection creation in coroutine environment
        $this->lock->lock();

        try {
            // Double-check: another coroutine might have created the connection
            if (isset($this->connection)) {
                if ($this->isConnectionAged()) {
                    $this->closeAgedConnection();
                } else {
                    return $this->connection->getResource();
                }
            }

            // Check if pool is closed before creating connection
            if (!isset($this->connectionFactory)) {
                throw new ConnectionException("Connection pool '{$this->poolName}' is closed");
            }

            $conn = null;
            // Use atomic operation for thread-safe ID generation
            $id = $this->connectionIdCounter->add(1);
            $this->logger?->info(static::TAG.'create connection', ['pool' => $this->poolName, 'id' => $id]);
            $factory = $this->connectionFactory;
            $ret = \call_user_func_array($factory, [$id, &$conn]);
            // Factory may set $conn by reference, otherwise use return value
            if (null === $conn) { // @phpstan-ignore identical.alwaysTrue
                $conn = $ret;
            }
            if (null === $conn) {
                throw new ConnectionException("Connection factory returned null for pool '{$this->poolName}'");
            }

            $this->connection = new Connection($id, $conn);

            return $this->connection->getResource();
        } catch (ConnectionException $e) {
            // 池已关闭、工厂返回 null 等已知异常保留原语义，
            // 不能伪装成 factoryFailed 掩盖真实原因
            throw $e;
        } catch (\Throwable $e) {
            // 连接工厂抛 Error（如构造器里的 TypeError）同样要包装成
            // ConnectionException，否则锁已释放但调用方拿到裸 Error
            throw ConnectionException::factoryFailed($this->poolName, $id ?? 0, $e);
        } finally {
            $this->lock->unlock();
        }
    }

    public function release(mixed $connection): void
    {
    }

    public function discard(mixed $connection): void
    {
        if (isset($this->connection) && $this->connection->getResource() === $connection) {
            $this->connection->close();
            unset($this->connection);
            $this->logger?->info(static::TAG.'Connection discarded', ['pool' => $this->poolName]);
        }
    }

    public function getName(): string
    {
        return $this->poolName;
    }

    /**
     * @return array<mixed>
     */
    public function getConnections(): array
    {
        if (!isset($this->connection)) {
            return [];
        }

        return [$this->connection->getResource()];
    }

    public function close(): void
    {
        if (isset($this->connection)) {
            $this->connection->close();
        }
        unset($this->connectionFactory, $this->connection);
    }
}
