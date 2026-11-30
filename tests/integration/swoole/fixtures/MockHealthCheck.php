<?php

declare(strict_types=1);

namespace kuiper\integration\swoole\fixtures;

use kuiper\swoole\pool\ConnectionHealthCheckInterface;

/**
 * 模拟健康检查类 - 用于测试连接池功能
 */
class MockHealthCheck implements ConnectionHealthCheckInterface
{
    public function isHealthy(mixed $connection): bool
    {
        if ($connection instanceof MockConnection) {
            return $connection->isOpen();
        }

        return true;
    }
}
