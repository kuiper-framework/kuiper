<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures\container_config;

/**
 * 文档示例 TestInjectable 类 - 用于 BeanAwareInjection 测试
 */
class TestInjectable
{
    public function getValue(): string
    {
        return 'injected';
    }
}
