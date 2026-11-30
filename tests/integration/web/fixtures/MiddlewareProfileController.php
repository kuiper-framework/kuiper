<?php

declare(strict_types=1);

namespace kuiper\integration\web\fixtures;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;

/**
 * 文档示例 ProfileController 类 - 用于测试 LoginOnly 中间件
 */
#[Controller]
class MiddlewareProfileController
{
    #[GetMapping("/profile")]
    public function profile(): array
    {
        return ['user' => 'current_user'];
    }

    #[GetMapping("/settings")]
    public function settings(): array
    {
        return ['settings' => []];
    }
}
