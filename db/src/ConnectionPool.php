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

namespace kuiper\db;

use kuiper\swoole\coroutine\Coroutine;
use kuiper\swoole\pool\PoolInterface;

class ConnectionPool implements ConnectionPoolInterface
{
    /**
     * @var ConnectionInterface[]
     */
    private array $connections = [];

    public function __construct(private readonly PoolInterface $pool)
    {
    }

    public function take(): ConnectionInterface
    {
        if (isset($this->connections[$this->getCoroutineId()])) {
            return $this->connections[$this->getCoroutineId()];
        }

        $connection = $this->pool->take();
        if (!$connection instanceof ConnectionInterface) {
            throw new \UnexpectedValueException('Pool returned invalid connection type: '.get_debug_type($connection));
        }

        return $this->connections[$this->getCoroutineId()] = $connection;
    }

    public function release(ConnectionInterface $connection): void
    {
        if ($connection->inTransaction()) {
            return;
        }
        unset($this->connections[$this->getCoroutineId()]);
        $this->pool->release($connection);
    }

    private function getCoroutineId(): int
    {
        return Coroutine::getCoroutineId();
    }
}
