<?php

declare(strict_types=1);

namespace kuiper\integration\reflection\fixtures;

/**
 * 用户仓储类
 */
class UserRepository
{
    /**
     * 根据用户 ID 查找用户
     *
     * @param int $userId 用户 ID
     * @return User|null 用户对象，未找到时返回 null
     * @throws \InvalidArgumentException 如果用户 ID 无效
     */
    public function findById(int $userId): ?User
    {
        return null;
    }

    /**
     * 创建新用户
     *
     * @param array{name: string, email: string, age: int} $data 用户数据
     * @return User 创建的用户对象
     */
    public function create(array $data): User
    {
        return new User();
    }

    /**
     * 返回所有用户
     *
     * @return array<int, User>
     */
    public function findAll(): array
    {
        return [];
    }

    /**
     * 查找第一个用户
     *
     * @return User|null
     */
    public function findFirst(): ?User
    {
        return null;
    }
}
