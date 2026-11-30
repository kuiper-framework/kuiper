<?php

declare(strict_types=1);

namespace kuiper\integration\swoole\fixtures;

use kuiper\swoole\coroutine\Coroutine;

/**
 * 文档示例 RequestContext 类 - 用于测试协程上下文管理
 */
class RequestContext
{
    public static function set(string $key, mixed $value): void
    {
        $context = Coroutine::getContext();
        $context[$key] = $value;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $context = Coroutine::getContext();
        return $context[$key] ?? $default;
    }

    public static function has(string $key): bool
    {
        $context = Coroutine::getContext();
        return isset($context[$key]);
    }

    public static function remove(string $key): void
    {
        $context = Coroutine::getContext();
        unset($context[$key]);
    }
}
