<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures\injection_modes;

/**
 * 文档示例 UserRepositoryInterface 接口.
 */
interface UserRepositoryInterface
{
    public function find(int $id): ?User;
}
