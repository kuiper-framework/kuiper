<?php

declare(strict_types=1);

namespace kuiper\cache\fixture\cacheable;

use kuiper\cache\attribute\Cacheable;

/**
 * 嵌套用例：外层标注 #[Cacheable]，内层未标注——缓存时内层类不进
 * 白名单，反序列化后内层为 __PHP_Incomplete_Class，整条按 miss 处理.
 */
#[Cacheable]
class CacheableNestedDto implements CacheableItemInterface
{
    public function __construct(
        public readonly PlainInnerDto $inner = new PlainInnerDto(),
    ) {
    }

    public function getId(): string
    {
        return 'nested-1';
    }
}
