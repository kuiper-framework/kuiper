<?php

declare(strict_types=1);

namespace kuiper\serializer\fixtures;

/**
 * 测试用类 - 嵌套对象
 */
class TestNestedObject
{
    public function __construct(
        public readonly string $name,
        public readonly TestNestedChild $nested
    ) {
    }
}
