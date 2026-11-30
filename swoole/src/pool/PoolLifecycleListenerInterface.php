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
 * Interface for listening to pool lifecycle events.
 */
interface PoolLifecycleListenerInterface
{
    /**
     * Called when the pool is initialized.
     */
    public function onPoolInitialize(PoolInterface $pool): void;

    /**
     * Called when the pool is closed.
     */
    public function onPoolClose(PoolInterface $pool): void;

    /**
     * Called after a connection is created.
     */
    public function onConnectionCreate(ConnectionInterface $connection): void;

    /**
     * Called before a connection is released back to the pool.
     */
    public function onConnectionRelease(ConnectionInterface $connection): void;

    /**
     * Called before a connection is destroyed.
     */
    public function onConnectionDestroy(ConnectionInterface $connection): void;
}
