<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures\injection_modes;

use DI\Attribute\Inject;
use kuiper\di\attribute\Component;

/**
 * 文档示例 UserControllerWithPropertyInjection 类 - 属性注入.
 */
#[Component]
class UserControllerWithPropertyInjection
{
    #[Inject]
    private UserService $userService;

    public function getUserService(): UserService
    {
        return $this->userService;
    }
}
