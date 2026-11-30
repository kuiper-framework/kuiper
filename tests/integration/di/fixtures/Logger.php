<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

use kuiper\di\attribute\Component;

/**
 * 文档示例 Logger 类 - 使用 Component 注解.
 */
#[Component]
class Logger
{
    private array $logs = [];

    public function log(string $message): void
    {
        $this->logs[] = $message;
    }

    /**
     * @return array<int, string>
     */
    public function getLogs(): array
    {
        return $this->logs;
    }
}
