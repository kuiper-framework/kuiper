<?php

declare(strict_types=1);

namespace kuiper\integration\web\fixtures;

use RuntimeException;

/**
 * 文档示例 UserNotFoundException 类 - 用于测试
 */
class UserNotFoundException extends RuntimeException
{
    public function __construct(int $userId)
    {
        parent::__construct(
            "User with ID {$userId} not found",
            404
        );
    }
}
