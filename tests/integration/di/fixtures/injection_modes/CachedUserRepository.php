<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures\injection_modes;

/**
 * 文档示例 CachedUserRepository 类 - 装饰器模式.
 */
class CachedUserRepository implements UserRepositoryInterface
{
    public function __construct(
        private readonly UserRepositoryInterface $repository
    ) {
    }

    public function find(int $id): ?User
    {
        return $this->repository->find($id);
    }
}
