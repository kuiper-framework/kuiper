<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures\injection_modes;

/**
 * 文档示例 Connection 类.
 */
class Connection
{
    public function getName(): string
    {
        return 'db.connection';
    }
}
