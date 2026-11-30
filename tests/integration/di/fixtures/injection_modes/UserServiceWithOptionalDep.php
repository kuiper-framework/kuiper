<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures\injection_modes;

use Psr\Log\LoggerInterface;

/**
 * 文档示例 UserServiceWithOptionalDep 类 - 可选依赖.
 */
class UserServiceWithOptionalDep
{
    public function __construct(
        private readonly UserRepositoryInterface $repository,
        private readonly ?LoggerInterface $logger = null
    ) {
    }

    public function getRepository(): UserRepositoryInterface
    {
        return $this->repository;
    }

    public function getLogger(): ?LoggerInterface
    {
        return $this->logger;
    }
}
