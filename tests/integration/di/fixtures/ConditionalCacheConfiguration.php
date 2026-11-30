<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Configuration;

/**
 * 文档示例 ConditionalCacheConfiguration 类 - 用于测试条件化 Bean.
 */
#[Configuration]
class ConditionalCacheConfiguration
{
    private bool $useRedis = false;

    public function __construct(bool $useRedis = false)
    {
        $this->useRedis = $useRedis;
    }

    #[Bean]
    public function conditionalCache(): CacheInterface
    {
        if ($this->useRedis) {
            return new RedisCache('redis://localhost');
        }

        return new ArrayCache();
    }

    public function setUseRedis(bool $useRedis): void
    {
        $this->useRedis = $useRedis;
    }
}
