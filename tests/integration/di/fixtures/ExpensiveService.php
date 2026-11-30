<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

use kuiper\di\attribute\Component;

/**
 * 文档示例 ExpensiveService 类 - 用于测试单例性能.
 */
#[Component]
class ExpensiveService
{
    private int $initTime;

    public function __construct()
    {
        // 模拟耗时初始化
        $this->initTime = time();
    }

    public function getInitTime(): int
    {
        return $this->initTime;
    }
}
