<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Configuration;
use kuiper\di\DefinitionConfiguration;

/**
 * 文档示例 DatabaseConfiguration 类 - 用于测试配置依赖管理.
 */
#[Configuration]
class AdvancedDatabaseConfiguration implements DefinitionConfiguration
{
    #[Bean('db.connection')]
    public function connection(): Connection
    {
        return new Connection('localhost', 3306);
    }

    public function getDefinitions(): array
    {
        return [];
    }
}
