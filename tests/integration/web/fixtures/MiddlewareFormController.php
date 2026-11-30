<?php

declare(strict_types=1);

namespace kuiper\integration\web\fixtures;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\PostMapping;
use kuiper\di\attribute\Component;

/**
 * 文档示例 FormController 类 - 用于测试 CsrfToken 中间件
 */
#[Controller]
#[Component]
class MiddlewareFormController
{
    #[PostMapping("/submit")]
    public function submit(): array
    {
        return ['submitted' => true];
    }

    #[PostMapping("/multi-step")]
    public function multiStep(): array
    {
        return ['step' => 'completed'];
    }
}
