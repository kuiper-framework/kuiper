<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures\injection_modes;

/**
 * 文档示例 ArrayCache 类 - 简单缓存实现.
 */
class ArrayCache implements CacheInterface
{
    private array $data = [];

    public function get(string $key): mixed
    {
        return $this->data[$key] ?? null;
    }

    public function set(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
    }
}
