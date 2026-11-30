<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

/**
 * 文档示例 UserRepository 类 - 用于测试 Bean 间依赖.
 */
class UserRepository
{
    private Connection $connection;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
    }

    public function getConnection(): Connection
    {
        return $this->connection;
    }

    public function findById(int $id): ?User
    {
        return new User("User{$id}");
    }
}
