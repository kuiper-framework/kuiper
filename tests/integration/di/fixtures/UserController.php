<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

use DI\Attribute\Inject;
use kuiper\di\attribute\Component;

/**
 * 文档示例 UserController 类 - 演示依赖注入.
 */
#[Component]
class UserController
{
    public function __construct(
        #[Inject]
        private readonly UserService $userService,
    ) {
    }

    public function create(string $name): User
    {
        return $this->userService->createUser($name);
    }
}
