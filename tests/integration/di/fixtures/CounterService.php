<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

use kuiper\di\attribute\Component;

/**
 * 文档示例 CounterService 类 - 用于测试无状态服务.
 */
#[Component]
class CounterService
{
    /**
     * 无状态方法 - 推荐做法.
     */
    public function increment(int $current): int
    {
        return $current + 1;
    }
}
