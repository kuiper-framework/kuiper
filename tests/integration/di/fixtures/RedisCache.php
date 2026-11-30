<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

/**
 * 文档示例 RedisCache 实现 - 用于测试命名 Bean 和多实现 Bean.
 */
class RedisCache implements CacheInterface
{
    private string $connectionString;

    public function __construct(?string $connectionString = null)
    {
        $this->connectionString = $connectionString ?? 'redis://localhost';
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
