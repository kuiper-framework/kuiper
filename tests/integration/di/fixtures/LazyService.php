<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

use kuiper\di\attribute\Component;

/**
 * 文档示例 LazyService 类 - 用于测试延迟加载.
 */
#[Component]
class LazyService
{
    public function __construct(
        private readonly HeavyService $heavy
    ) {
    }

    public function doWork(): string
    {
        return $this->heavy->doWork();
    }

    public function getHeavyService(): HeavyService
    {
        return $this->heavy;
    }
}
