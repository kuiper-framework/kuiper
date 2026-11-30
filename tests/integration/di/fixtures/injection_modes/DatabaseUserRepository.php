<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures\injection_modes;

/**
 * 文档示例 DatabaseUserRepository 类.
 */
class DatabaseUserRepository implements UserRepositoryInterface
{
    public function find(int $id): ?User
    {
        return new User($id, 'User from Database');
    }
}
