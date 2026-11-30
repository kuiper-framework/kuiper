<?php

declare(strict_types=1);

namespace kuiper\integration\reflection\fixtures;

/**
 * 示例类 - 用于测试 @var 标签
 */
class Example
{
    /**
     * @var array<string, int>
     */
    private array $counts;

    /**
     * @var 'read'|'write'|'execute'
     */
    private string $permission;
}
