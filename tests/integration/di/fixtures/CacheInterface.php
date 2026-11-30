<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

/**
 * 文档示例 CacheInterface 接口.
 */
interface CacheInterface
{
    public function get(string $key): ?string;

    public function set(string $key, string $value): void;
}
