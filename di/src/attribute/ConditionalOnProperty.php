<?php

declare(strict_types=1);

namespace kuiper\di\attribute;

/**
 * 仅当配置项存在（且可选地等于指定值）时注册该 Bean.
 *
 * 可重复：同一 Bean 上标注多个条件时全部满足（AND）才生效.
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final class ConditionalOnProperty
{
    public function __construct(
        public readonly string $name,
        public readonly mixed $hasValue = null,
    ) {
    }
}
