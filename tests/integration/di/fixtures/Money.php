<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

/**
 * 文档示例 Money 类 - 用于测试原型作用域.
 */
class Money
{
    public function __construct(
        private readonly float $amount,
        private readonly string $currency = 'USD'
    ) {
    }

    public function getAmount(): float
    {
        return $this->amount;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }
}
