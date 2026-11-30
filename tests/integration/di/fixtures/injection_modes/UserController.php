<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures\injection_modes;

/**
 * 文档示例 UserController 类 - 构造器注入.
 */
class UserController
{
    public function __construct(
        private readonly UserService $userService
    ) {
    }

    public function show(int $id): User
    {
        return $this->userService->find($id);
    }

    public function getUserService(): UserService
    {
        return $this->userService;
    }
}
