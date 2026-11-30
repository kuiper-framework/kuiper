<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures\container_config;

use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Configuration;

/**
 * 文档示例 Configuration 类 - 用于测试配置类
 */
#[Configuration]
class TestConfiguration
{
    #[Bean]
    public function testService(): TestService
    {
        return new TestService();
    }
}
