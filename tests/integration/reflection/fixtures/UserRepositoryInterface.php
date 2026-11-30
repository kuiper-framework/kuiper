<?php

declare(strict_types=1);

namespace kuiper\integration\reflection\fixtures;

/**
 * 用户仓储接口
 */
interface UserRepositoryInterface
{
    /**
     * 根据用户 ID 查找用户
     *
     * @param int $userId 用户 ID
     * @return User|null 用户对象
     */
    public function findById(int $userId): ?User;
}
