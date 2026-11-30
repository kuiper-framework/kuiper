<?php

declare(strict_types=1);

namespace kuiper\rpc\client\tests\fixtures;

class CreateOrder
{
    public function __construct(
        public readonly string $productId,
        public readonly int $quantity,
        public readonly float $price,
    ) {
    }

    public function toArray(): array
    {
        return [
            'product_id' => $this->productId,
            'quantity' => $this->quantity,
            'price' => $this->price,
        ];
    }
}
