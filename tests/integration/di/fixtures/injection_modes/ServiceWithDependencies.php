<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures\injection_modes;

/**
 * 文档示例 ServiceWithDependencies 类.
 */
class ServiceWithDependencies
{
    public function __construct(
        private readonly Connection $connection,
        private readonly CacheInterface $cache
    ) {
    }

    public function getConnection(): Connection
    {
        return $this->connection;
    }

    public function getCache(): CacheInterface
    {
        return $this->cache;
    }
}
