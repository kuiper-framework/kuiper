<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures\injection_modes;

use DI\Attribute\Inject;
use kuiper\di\attribute\Component;

/**
 * 文档示例 CacheService 类 - 命名注入.
 */
#[Component]
class CacheService
{
    #[Inject(name: 'redisCache')]
    private CacheInterface $cache;

    public function getCache(): CacheInterface
    {
        return $this->cache;
    }
}
