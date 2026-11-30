<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

use kuiper\di\attribute\Service;

/**
 * 文档示例 UserService 类 - 使用 Service 注解.
 */
#[Service]
class UserService
{
    private ?Connection $connection;

    public function __construct(?Connection $connection = null)
    {
        $this->connection = $connection;
    }

    public function createUser(string $name): User
    {
        return new User($name);
    }

    public function getConnection(): ?Connection
    {
        return $this->connection;
    }
}
