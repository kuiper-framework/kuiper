<?php

declare(strict_types=1);

namespace kuiper\reflection\fixtures;

/**
 * 静态分析重建 attribute 的测试用属性类：参数覆盖 ::class 的各种写法与
 * 无法静态求值的形态（全局常量、表达式、数组内类常量）.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class HandlerAttribute
{
    /**
     * @param array<mixed> $handlers
     */
    public function __construct(
        public readonly string $single = '',
        public readonly string $alias = '',
        public readonly string $relative = '',
        public readonly string $qualified = '',
        public readonly string $selfClass = '',
        public readonly string $staticClass = '',
        public readonly array $handlers = [],
        public readonly mixed $other = null,
    ) {
    }
}
