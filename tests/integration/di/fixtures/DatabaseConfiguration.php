<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Configuration;
use kuiper\di\DefinitionConfiguration;

/**
 * 文档示例 DatabaseConfiguration 类 - 用于测试配置类.
 */
#[Configuration]
class DatabaseConfiguration implements DefinitionConfiguration
{
    #[Bean]
    public function connection(): Connection
    {
        return new Connection('localhost', 3306);
    }

    #[Bean('db.connection')]
    public function namedConnection(): Connection
    {
        return new Connection('db.example.com', 5432);
    }

    public function getDefinitions(): array
    {
        return [];
    }
}
