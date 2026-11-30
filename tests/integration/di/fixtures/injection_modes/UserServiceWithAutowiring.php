<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures\injection_modes;

use Psr\Log\LoggerInterface;

/**
 * 文档示例 UserServiceWithAutowiring 类 - 自动装配.
 */
class UserServiceWithAutowiring
{
    public function __construct(
        private readonly UserRepositoryInterface $repository,
        private readonly LoggerInterface $logger
    ) {
    }

    public function getRepository(): UserRepositoryInterface
    {
        return $this->repository;
    }

    public function getLogger(): LoggerInterface
    {
        return $this->logger;
    }
}
