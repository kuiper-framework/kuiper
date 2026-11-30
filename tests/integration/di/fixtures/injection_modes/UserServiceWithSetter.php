<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures\injection_modes;

use DI\Attribute\Inject;
use Psr\Log\LoggerInterface;

/**
 * 文档示例 UserServiceWithSetter 类 - Setter 注入.
 */
class UserServiceWithSetter
{
    private LoggerInterface $logger;

    #[Inject()]
    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    public function getLogger(): LoggerInterface
    {
        return $this->logger;
    }
}
