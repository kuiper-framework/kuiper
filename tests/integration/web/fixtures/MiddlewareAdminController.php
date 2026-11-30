<?php

declare(strict_types=1);

namespace kuiper\integration\web\fixtures;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\attribute\PostMapping;
use kuiper\web\attribute\DeleteMapping;

/**
 * 文档示例 AdminController 类 - 用于测试 PreAuthorize 中间件
 */
#[Controller]
class MiddlewareAdminController
{
    #[GetMapping("/admin/users")]
    public function listUsers(): array
    {
        return ['users' => []];
    }

    #[PostMapping("/admin/users")]
    public function createUser(): array
    {
        return ['created' => true];
    }

    #[DeleteMapping("/admin/users/{id}")]
    public function deleteUser(int $id): array
    {
        return ['deleted' => true];
    }
}
