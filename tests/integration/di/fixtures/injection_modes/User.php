<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures\injection_modes;

/**
 * 文档示例 User 类.
 */
class User
{
    public function __construct(
        public readonly int $id,
        public readonly string $name
    ) {
    }
}
