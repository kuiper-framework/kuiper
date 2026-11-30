<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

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
}
