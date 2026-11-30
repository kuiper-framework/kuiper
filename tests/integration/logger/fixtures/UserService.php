<?php

declare(strict_types=1);

namespace kuiper\integration\logger\fixtures;

use Psr\Log\LoggerInterface;

/**
 * 文档示例UserService类 - 用于测试构造函数注入LoggerInterface
 */
class UserService
{
    private $lastLogMessage;

    public function __construct(
        private readonly LoggerInterface $logger
    ) {
    }

    public function createUser(string $name, string $email): void
    {
        $this->logger->info('Creating user', [
            'name' => $name,
            'email' => $email,
        ]);

        try {
            // 创建用户逻辑
            $this->logger->info('User created successfully', [
                'name' => $name,
            ]);

            $this->lastLogMessage = 'User created successfully';
        } catch (\Exception $e) {
            $this->logger->error('Failed to create user', [
                'name' => $name,
                'error' => $e->getMessage(),
            ]);

            $this->lastLogMessage = 'Failed to create user';
            throw $e;
        }
    }

    public function getLastLogMessage()
    {
        return $this->lastLogMessage;
    }
}
