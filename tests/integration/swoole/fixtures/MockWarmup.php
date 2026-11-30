<?php

declare(strict_types=1);

namespace kuiper\integration\swoole\fixtures;

use kuiper\swoole\pool\ConnectionWarmupInterface;

/**
 * 模拟连接预热类 - 用于测试连接池功能
 */
class MockWarmup implements ConnectionWarmupInterface
{
    private bool $called = false;

    public function warmup(mixed $connection): void
    {
        $this->called = true;
    }

    public function wasCalled(): bool
    {
        return $this->called;
    }
}
