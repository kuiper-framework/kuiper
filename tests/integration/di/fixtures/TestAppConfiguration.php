<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Configuration;

/**
 * 文档示例 AppConfiguration 类 - 使用 Configuration 和 Bean 注解.
 */
#[Configuration]
class TestAppConfiguration
{
    #[Bean]
    public function databaseConnection(): Connection
    {
        return new Connection('localhost', 3306);
    }

    #[Bean('cache')]
    public function redisCache(): CacheInterface
    {
        return new SimpleCache();
    }
}
