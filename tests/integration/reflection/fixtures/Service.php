<?php

declare(strict_types=1);

namespace kuiper\integration\reflection\fixtures;

/**
 * 服务类 - 用于测试 @param 标签
 */
class Service
{
    /**
     * @param array<string, mixed> $options 配置选项
     * @param bool $enabled 是否启用
     * @return void
     */
    public function configure(array $options, bool $enabled): void
    {
    }
}
