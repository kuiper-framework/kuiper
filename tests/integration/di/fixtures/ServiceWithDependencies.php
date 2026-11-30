<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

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
}
