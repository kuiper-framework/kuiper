<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

/**
 * 文档示例 MemcachedCache 实现 - 用于测试多实现 Bean.
 */
class MemcachedCache implements CacheInterface
{
    private string $connectionString;

    public function __construct(?string $connectionString = null)
    {
        $this->connectionString = $connectionString ?? 'memcached://localhost';
    }

    public function getConnectionString(): string
    {
        return $this->connectionString;
    }

    public function get(string $key): ?string
    {
        return null;
    }

    public function set(string $key, string $value): void
    {
    }
}
