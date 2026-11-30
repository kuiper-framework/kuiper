<?php

declare(strict_types=1);

namespace kuiper\reflection\fixtures;

use kuiper\reflection\ReflectionTypeInterface;
use kuiper\reflection\TypeFilterInterface;

// 测试用的替代过滤器
class AlternativeFilter implements TypeFilterInterface
{
    public function __construct(private readonly ReflectionTypeInterface $type)
    {
    }

    public function isValid(mixed $value): bool
    {
        return false; // 总是返回 false
    }

    public function sanitize(mixed $value): mixed
    {
        return null;
    }
}
