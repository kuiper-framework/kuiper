<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures\injection_modes;

use Psr\Log\LoggerInterface;

/**
 * 文档示例 OrderService 类 - 多依赖注入.
 */
class OrderService
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly ProductRepository $productRepository,
        private readonly LoggerInterface $logger
    ) {
    }

    public function getUserRepository(): UserRepository
    {
        return $this->userRepository;
    }

    public function getProductRepository(): ProductRepository
    {
        return $this->productRepository;
    }

    public function getLogger(): LoggerInterface
    {
        return $this->logger;
    }
}
