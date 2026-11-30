<?php

declare(strict_types=1);

namespace kuiper\di\attribute;

/**
 * 仅当指定类/接口不存在时注册该 Bean.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class ConditionalOnMissingClass
{
    public function __construct(public readonly string $className)
    {
    }
}
