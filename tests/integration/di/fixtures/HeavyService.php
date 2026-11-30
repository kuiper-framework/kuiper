<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

/**
 * 文档示例 HeavyService 类 - 用于测试延迟加载.
 */
class HeavyService
{
    private bool $initialized = false;

    public function __construct()
    {
        // 模拟重型初始化
        $this->initialized = true;
    }

    public function isInitialized(): bool
    {
        return $this->initialized;
    }

    public function doWork(): string
    {
        return 'Heavy work done';
    }
}
