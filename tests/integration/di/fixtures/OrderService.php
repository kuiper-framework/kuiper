<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

use kuiper\di\attribute\Service;

/**
 * 文档示例 OrderService 类 - 使用带 value 参数的 Service 注解.
 */
#[Service('orderService')]
class OrderService
{
    /**
     * @param array<int, string> $items
     */
    public function createOrder(array $items): Order
    {
        return new Order($items);
    }
}
