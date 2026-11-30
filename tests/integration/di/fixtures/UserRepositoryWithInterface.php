<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

use kuiper\di\attribute\Component;

/**
 * 文档示例 UserRepository 类 - 实现接口并通过组件扫描注册.
 */
#[Component]
class UserRepositoryWithInterface implements UserRepositoryInterface
{
    private array $users = [];

    public function __construct()
    {
        // 初始化一些测试数据
        $this->users[1] = new User('User 1');
        $this->users[2] = new User('User 2');
    }

    public function find(int $id): ?User
    {
        return $this->users[$id] ?? null;
    }
}
