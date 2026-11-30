<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

use kuiper\di\attribute\Component;

/**
 * 文档示例 UserService 类 - 使用带名称的 Component 注解.
 */
#[Component('userService')]
class UserServiceWithNamedComponent
{
    public function createUser(string $name): User
    {
        return new User($name);
    }
}
