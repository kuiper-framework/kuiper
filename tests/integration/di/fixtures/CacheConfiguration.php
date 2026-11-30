<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Configuration;
use kuiper\di\DefinitionConfiguration;

/**
 * 文档示例 CacheConfiguration 类 - 用于测试配置类依赖和多实现 Bean.
 */
#[Configuration(dependsOn: [DatabaseConfiguration::class])]
class CacheConfiguration implements DefinitionConfiguration
{
    private bool $useRedis = true;

    #[Bean]
    public function cache(Connection $connection): CacheInterface
    {
        // 可以依赖其他配置类的 Bean
        return new RedisCache('redis://localhost');
    }

    #[Bean('redisCacheBean')]
    public function redisCacheBean(): CacheInterface
    {
        return new RedisCache('redis://localhost');
    }

    #[Bean('memcachedCache')]
    public function memcachedCache(): CacheInterface
    {
        return new MemcachedCache('memcached://localhost');
    }

    #[Bean]
    public function defaultCache(): CacheInterface
    {
        // 默认使用 Redis
        return new RedisCache('redis://localhost');
    }

    #[Bean('primaryCache')]
    public function primaryCache(): CacheInterface
    {
        return new RedisCache('redis://localhost');
    }

    #[Bean('cache')]
    public function cacheAlias(): CacheInterface
    {
        return new RedisCache('redis://localhost');
    }

    public function getDefinitions(): array
    {
        return [];
    }
}
