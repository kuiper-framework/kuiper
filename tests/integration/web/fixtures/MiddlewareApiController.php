<?php

declare(strict_types=1);

namespace kuiper\integration\web\fixtures;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\attribute\PostMapping;

/**
 * 文档示例 ApiController 类 - 用于测试 RateLimit 中间件
 */
#[Controller]
class MiddlewareApiController
{
    #[GetMapping("/api/data")]
    public function getData(): array
    {
        return ['data' => []];
    }

    #[PostMapping("/api/submit")]
    public function submit(): array
    {
        return ['submitted' => true];
    }
}
