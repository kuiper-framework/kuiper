<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

use kuiper\di\attribute\Component;

/**
 * 文档示例 UserService 类 - 用于测试 Bean 感知注入.
 */
#[Component]
class BeanAwareUserService
{
    public function __construct(
        private readonly CacheInterface $cache
    ) {
    }

    public function getCache(): CacheInterface
    {
        return $this->cache;
    }
}
