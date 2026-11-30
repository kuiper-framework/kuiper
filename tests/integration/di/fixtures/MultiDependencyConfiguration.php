<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

use kuiper\di\attribute\Configuration;
use kuiper\di\DefinitionConfiguration;

/**
 * 文档示例 ServiceConfiguration 类 - 用于测试多依赖配置.
 */
#[Configuration(dependsOn: [
    AdvancedDatabaseConfiguration::class,
    CacheConfiguration::class,
])]
class MultiDependencyConfiguration implements DefinitionConfiguration
{
    public function getDefinitions(): array
    {
        return [];
    }
}
