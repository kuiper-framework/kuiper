<?php

declare(strict_types=1);

namespace kuiper\integration\logger\fixtures;

use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;

/**
 * 文档示例UserRepository类 - 用于测试LoggerAwareInterface
 */
class UserRepository implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    private $lastLogMessage;

    public function save(array $data): bool
    {
        $this->logger->info('Saving user data', $data);

        $this->lastLogMessage = 'Saving user data';

        // 保存逻辑
        return true;
    }

    public function getLastLogMessage()
    {
        return $this->lastLogMessage;
    }
}
