<?php

declare(strict_types=1);

namespace kuiper\otel\test;

/**
 * 不依赖真实 Redis 服务的连接替身.
 *
 * 继承 `\Redis`（因此需要 redis 扩展），把建连与连接状态检查全部本地短路，
 * 让「\Redis Bean 能否解析」这类容器级断言不需要真实 Redis 服务。
 */
final class FakeRedisConnection extends \Redis
{
    public function connect(
        string $host,
        int $port = 6379,
        float $timeout = 0.0,
        ?string $persistent_id = null,
        int $retry_interval = 0,
        float $read_timeout = 0.0,
        ?array $context = null,
    ): bool {
        return true;
    }

    public function isConnected(): bool
    {
        return true;
    }
}
