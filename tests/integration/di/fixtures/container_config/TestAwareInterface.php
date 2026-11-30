<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures\container_config;

/**
 * 文档示例 TestAwareInterface 接口 - 用于 BeanAwareInjection 测试
 */
interface TestAwareInterface
{
    public function setTestInjectable(TestInjectable $injectable): void;
}
