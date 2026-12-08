<?php

declare(strict_types=1);

namespace kuiper\integration\cache;

use kuiper\cache\stash\driver\RedisDriver;
use kuiper\cache\stash\KeyValidator;
use Redis;

/**
 * Redis 集成测试的连接与守卫工具.
 *
 * 连接参数走 KUIPER_TEST_REDIS_HOST / _PORT / _AUTH / _DATABASE 环境变量
 * （默认 127.0.0.1:6379，无认证）。连不上时测试用例 skip：
 *
 *   docker compose -f tests/integration/cache/docker-compose.yml up -d
 */
final class RedisTestSupport
{
    public const DEFAULT_HOST = '127.0.0.1';

    public const DEFAULT_PORT = 6379;

    private function __construct()
    {
    }

    /**
     * 创建真实 \Redis 连接；连不上返回 null（调用方 markTestSkipped）.
     *
     * 无 redis 扩展时 \Redis 类不存在（new 会抛 Error 而非 RedisException），
     * 同样返回 null——无扩展形态必须干净 skip 而不是 fatal（TODO #59）。
     */
    public static function createRedis(): ?\Redis
    {
        if (!class_exists(\Redis::class)) {
            return null;
        }
        try {
            return self::newRedis();
        } catch (\RedisException) {
            return null;
        }
    }

    public static function newRedis(): \Redis
    {
        $redis = new \Redis();
        $host = (string) (getenv('KUIPER_TEST_REDIS_HOST') ?: self::DEFAULT_HOST);
        $port = (int) (getenv('KUIPER_TEST_REDIS_PORT') ?: self::DEFAULT_PORT);
        $timeout = 2.0;
        $redis->connect($host, $port, $timeout);
        $auth = getenv('KUIPER_TEST_REDIS_AUTH');
        if (false !== $auth && '' !== $auth) {
            $redis->auth($auth);
        }
        $database = (int) (getenv('KUIPER_TEST_REDIS_DATABASE') ?: 0);
        if (0 !== $database) {
            $redis->select($database);
        }

        return $redis;
    }

    public static function skipMessage(): string
    {
        return 'Redis 不可用。可用 docker compose -f tests/integration/cache/docker-compose.yml up -d 启动测试库'
            .'，或通过 KUIPER_TEST_REDIS_* 环境变量指定连接';
    }

    /**
     * 驱动实例（真实 Redis），namespace 前缀与 allowed_classes 可覆盖.
     *
     * @param array<string, mixed> $options
     */
    public static function createDriver(?\Redis $redis = null, array $options = []): RedisDriver
    {
        return new RedisDriver(array_merge([
            'redis' => $redis ?? self::newRedis(),
            'prefix' => 'kuiper-test:',
            'allowed_classes' => false,
        ], $options));
    }

    /**
     * 清空测试命名空间下本测试写出的键（prefix 匹配），避免污染共享实例.
     */
    public static function cleanup(?\Redis $redis = null, string $prefix = 'kuiper-test:'): void
    {
        $redis ??= self::newRedis();
        $iterator = null;
        do {
            $keys = $redis->scan($iterator, addcslashes($prefix, '*?[]\\').'*', 500);
            if (false === $keys) {
                break;
            }
            foreach ($keys as $key) {
                $redis->del($key);
            }
        } while (0 !== (int) $iterator);
    }

    public static function normalizeKey(string $key): string
    {
        KeyValidator::assertValid($key);

        return $key;
    }
}
