<?php

declare(strict_types=1);

namespace kuiper\rpc\client\tests\fixtures;

use kuiper\rpc\attribute\RpcClient;

#[RpcClient(service: 'OrderService', ns: 'App\\Services', version: '1.0')]
interface OrderServiceInterface
{
    public function getOrder(string $orderId): Order;

    public function createOrder(CreateOrder $data): int;
}
