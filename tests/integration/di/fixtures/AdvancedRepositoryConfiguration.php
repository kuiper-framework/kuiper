<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

use DI\Attribute\Inject;
use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Configuration;
use kuiper\di\DefinitionConfiguration;

/**
 * 文档示例 RepositoryConfiguration 类 - 用于测试配置依赖管理.
 */
#[Configuration(dependsOn: [AdvancedDatabaseConfiguration::class])]
class AdvancedRepositoryConfiguration implements DefinitionConfiguration
{
    #[Bean]
    public function userRepository(
        #[Inject('db.connection')] Connection $connection
    ): UserRepository {
        return new UserRepository($connection);
    }

    public function getDefinitions(): array
    {
        return [];
    }
}
