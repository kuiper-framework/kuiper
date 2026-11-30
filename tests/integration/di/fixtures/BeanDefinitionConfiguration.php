<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Configuration;

/**
 * 文档示例 AppConfiguration 类 - 用于测试基本 Bean 定义.
 */
#[Configuration]
class BeanDefinitionConfiguration
{
    #[Bean]
    public function databaseConnection(): Connection
    {
        return new Connection('localhost', 3306, 'user', 'pass');
    }

    #[Bean('docRedisCache')]
    public function cache(): CacheInterface
    {
        return new RedisCache('redis://localhost');
    }

    #[Bean]
    public function userService(Connection $connection): UserService
    {
        return new UserService($connection);
    }

    #[Bean]
    public function userRepository(Connection $connection): UserRepository
    {
        return new UserRepository($connection);
    }
}
