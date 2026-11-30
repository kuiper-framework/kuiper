<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

use DI\Attribute\Inject;
use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Configuration;
use Psr\Log\LoggerInterface;

/**
 * 文档示例 ServiceConfiguration 类 - 用于测试 Bean 依赖注入和生命周期回调.
 */
#[Configuration]
class ServiceConfiguration
{
    private ?LoggerInterface $logger = null;

    #[Inject]
    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    #[Bean]
    public function userServiceWithConnection(Connection $connection): UserService
    {
        return new UserService($connection);
    }

    #[Bean('userServiceWithNamedConnection')]
    public function createUserServiceWithNamedConnection(Connection $connection): UserService
    {
        return new UserService($connection);
    }

    #[Bean]
    public function initializedConnection(): Connection
    {
        $connection = new Connection('localhost', 3306);
        // 模拟初始化连接
        return $connection;
    }
}
