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

/**
 * Exception for connection-related errors.
 */
class ConnectionException extends PoolException
{
    public static function closeFailed(
        object $resource,
        string $method,
        \Exception $previous,
    ): self {
        $resourceClass = get_class($resource);

        return new self(
            sprintf(
                'Failed to close connection resource %s::%s(): %s',
                $resourceClass,
                $method,
                $previous->getMessage()
            ),
            0,
            $previous
        );
    }

    public static function factoryFailed(
        string $poolName,
        int $connectionId,
        \Exception $previous,
    ): self {
        return new self(
            sprintf(
                'Failed to create connection for pool "%s" (id: %d): %s',
                $poolName,
                $connectionId,
                $previous->getMessage()
            ),
            0,
            $previous
        );
    }
}
