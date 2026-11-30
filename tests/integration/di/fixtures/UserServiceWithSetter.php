<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

use Psr\Log\LoggerInterface;

/**
 * 文档示例 UserServiceWithSetter 类 - Setter 注入.
 */
class UserServiceWithSetter
{
    private LoggerInterface $logger;

    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }
}
