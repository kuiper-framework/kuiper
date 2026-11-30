<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures\injection_modes;

use DI\Attribute\Inject;
use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Configuration;

/**
 * 文档示例 RepositoryConfiguration 类 - 多实现绑定.
 */
#[Configuration]
class RepositoryConfiguration
{
    #[Bean('userRepository')]
    public function userRepository(): UserRepositoryInterface
    {
        return new DatabaseUserRepository();
    }

    #[Bean('cachedUserRepository')]
    public function cachedUserRepository(
        #[Inject('userRepository')] UserRepositoryInterface $repository
    ): UserRepositoryInterface {
        return new CachedUserRepository($repository);
    }
}
