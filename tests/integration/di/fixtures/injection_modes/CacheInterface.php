<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures\injection_modes;

/**
 * 文档示例 CacheInterface 接口.
 */
interface CacheInterface
{
    public function get(string $key): mixed;

    public function set(string $key, mixed $value): void;
}
