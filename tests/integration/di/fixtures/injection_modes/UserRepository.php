<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures\injection_modes;

/**
 * 文档示例 UserRepository 类.
 */
class UserRepository
{
    public function find(int $id): ?User
    {
        return new User($id, 'User from DB');
    }
}
