<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

use kuiper\di\attribute\Component;

/**
 * 文档示例 DatabaseConnection 类 - 用于测试单例作用域.
 */
#[Component]
class DatabaseConnection
{
    private string $host;
    private int $port;
    private bool $connected = false;

    public function __construct()
    {
        $this->host = 'localhost';
        $this->port = 3306;
    }

    public function connect(): void
    {
        $this->connected = true;
    }

    public function isConnected(): bool
    {
        return $this->connected;
    }

    public function getHost(): string
    {
        return $this->host;
    }
}
