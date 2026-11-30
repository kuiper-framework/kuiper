<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures\injection_modes;

/**
 * 文档示例 UserControllerWithInterface 类 - 接口注入.
 */
class UserControllerWithInterface
{
    public function __construct(
        private readonly UserRepositoryInterface $userRepository
    ) {
    }

    public function getRepository(): UserRepositoryInterface
    {
        return $this->userRepository;
    }
}
