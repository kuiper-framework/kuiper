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
 * Health check for TCP connections (Swoole Client, PDO, etc.).
 */
class TcpConnectionHealthCheck implements ConnectionHealthCheckInterface
{
    public function isHealthy(mixed $resource): bool
    {
        if (!\is_object($resource)) {
            return false;
        }

        // Check Swoole Client connection state
        if ($resource instanceof \Swoole\Client) {
            return true === $resource->isConnected();
        }

        // Check PDO connection
        if ($resource instanceof \PDO) {
            try {
                $resource->getAttribute(\PDO::ATTR_SERVER_INFO);

                return true;
            } catch (\PDOException $e) {
                return false;
            }
        }

        // Check resources with isConnected() method
        if (method_exists($resource, 'isConnected')) {
            try {
                $result = $resource->isConnected();

                return true === $result;
            } catch (\Exception $e) {
                return false;
            }
        }

        // Check resources with ping() method (e.g., Redis)
        if (method_exists($resource, 'ping')) {
            try {
                $result = $resource->ping();

                return true === $result || '+PONG' === $result || 'PONG' === $result;
            } catch (\Exception $e) {
                return false;
            }
        }

        // Default to true for unknown resource types
        return true;
    }
}
