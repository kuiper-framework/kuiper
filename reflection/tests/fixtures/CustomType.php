<?php

declare(strict_types=1);

namespace kuiper\reflection\fixtures;

use kuiper\reflection\ReflectionType;

// 测试用的自定义类型
class CustomType extends ReflectionType
{
    public function getName(): string
    {
        return 'custom';
    }
}
