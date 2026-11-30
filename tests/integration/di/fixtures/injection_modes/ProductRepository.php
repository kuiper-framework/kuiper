<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures\injection_modes;

/**
 * 文档示例 ProductRepository 类.
 */
class ProductRepository
{
    public function find(int $id): array
    {
        return ['id' => $id, 'name' => 'Product'];
    }
}
