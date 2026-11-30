<?php

declare(strict_types=1);

namespace kuiper\di\attribute;

/**
 * 仅当容器中还没有指定 Bean 定义时注册该 Bean.
 *
 * 用于提供默认实现，避免覆盖应用自定义的 Bean。
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class ConditionalOnMissingBean
{
    /**
     * @param string $beanName Bean 名称（通常是类名或接口名）
     */
    public function __construct(public readonly string $beanName)
    {
    }
}
