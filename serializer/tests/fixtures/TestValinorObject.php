<?php

declare(strict_types=1);

namespace kuiper\serializer\fixtures;

/**
 * 测试用类 - 简单对象
 */
class TestValinorObject
{
    public function __construct(
        public readonly string $name,
        public readonly int $value
    ) {
    }
}
