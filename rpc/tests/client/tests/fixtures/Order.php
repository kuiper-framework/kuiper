<?php

declare(strict_types=1);

namespace kuiper\rpc\client\tests\fixtures;

class Order
{
    public function __construct(
        public readonly string $orderId,
        public readonly string $status,
        public readonly float $amount,
        public readonly \DateTimeImmutable $createdAt,
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            $data['order_id'],
            $data['status'],
            (float) $data['amount'],
            new \DateTimeImmutable($data['created_at']),
        );
    }
}
