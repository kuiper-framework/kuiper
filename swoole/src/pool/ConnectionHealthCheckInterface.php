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
 * Interface for checking connection health.
 */
interface ConnectionHealthCheckInterface
{
    /**
     * Check if a connection resource is healthy and can be used.
     *
     * @param mixed $resource The connection resource to check
     *
     * @return bool true if the connection is healthy, false otherwise
     */
    public function isHealthy(mixed $resource): bool;
}
