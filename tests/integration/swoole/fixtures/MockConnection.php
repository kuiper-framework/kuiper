<?php

declare(strict_types=1);

namespace kuiper\integration\swoole\fixtures;

/**
 * 模拟连接类 - 用于测试连接池功能
 */
class MockConnection
{
    private int $id;
    private bool $open = true;

    public function __construct(int $id)
    {
        $this->id = $id;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function isOpen(): bool
    {
        return $this->open;
    }

    public function close(): void
    {
        $this->open = false;
    }
}
