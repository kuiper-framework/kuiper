<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures\injection_modes;

/**
 * 文档示例 UserRepositoryImpl 类 - 接口实现.
 */
class UserRepositoryImpl implements UserRepositoryInterface
{
    public function find(int $id): ?User
    {
        return new User($id, 'User from Repository');
    }
}
