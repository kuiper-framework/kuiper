<?php

declare(strict_types=1);

namespace kuiper\reflection\fixtures;

use kuiper\reflection\ReflectionTypeInterface;
use kuiper\reflection\TypeFilterInterface;

// 测试用的自定义过滤器
class CustomFilter implements TypeFilterInterface
{
    public function __construct(private readonly ReflectionTypeInterface $type)
    {
    }

    public function isValid(mixed $value): bool
    {
        return is_string($value);
    }

    public function sanitize(mixed $value): mixed
    {
        return is_string($value) ? strtoupper($value) : $value;
    }
}
