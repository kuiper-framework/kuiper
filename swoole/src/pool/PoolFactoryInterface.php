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

interface PoolFactoryInterface
{
    /**
     * Create pool.
     */
    public function create(string $poolName, callable $connectionFactory): PoolInterface;

    /**
     * Close all connections of every created pool, keeping the pools usable:
     * connections are rebuilt lazily on the next take().
     */
    public function resetAll(): void;
}
