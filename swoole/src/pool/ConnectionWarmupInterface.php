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
 * Interface for connection warmup.
 * Connection warmup is used to perform initialization operations
 * on newly created connections before they are used.
 */
interface ConnectionWarmupInterface
{
    /**
     * Warms up a connection resource.
     * This method is called after a connection is created and before
     * it is returned to the pool for use.
     *
     * @param mixed $resource The connection resource to warm up
     */
    public function warmup(mixed $resource): void;
}
