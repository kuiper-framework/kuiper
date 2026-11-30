<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

/**
 * 文档示例 Order 类.
 */
class Order
{
    /**
     * @param array<int, string> $items
     */
    public function __construct(private array $items)
    {
    }

    /**
     * @return array<int, string>
     */
    public function getItems(): array
    {
        return $this->items;
    }
}
