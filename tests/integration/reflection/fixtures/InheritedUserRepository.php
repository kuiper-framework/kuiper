<?php

declare(strict_types=1);

namespace kuiper\integration\reflection\fixtures;

/**
 * 继承用户仓储 - 用于测试 @inheritdoc
 */
class InheritedUserRepository implements UserRepositoryInterface
{
    /**
     * {@inheritdoc}
     */
    public function findById(int $userId): ?User
    {
        return null;
    }
}
