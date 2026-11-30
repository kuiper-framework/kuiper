<?php

declare(strict_types=1);

namespace kuiper\integration\web\fixtures;

use kuiper\web\attribute\ErrorHandler;
use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\di\attribute\Component;

/**
 * 文档示例 UserController 类 - 用于测试 ErrorHandler 属性
 */
#[Controller]
#[Component]
#[ErrorHandler(ValidationException::class)]
class ErrorHandlerUserController
{
    /**
     * 处理验证异常
     */
    public function onValidationException(ValidationException $e): array
    {
        return [
            'error' => 'Validation failed',
            'messages' => $e->getErrors(),
        ];
    }

    /**
     * 处理未找到异常
     */
    #[ErrorHandler(NotFoundException::class)]
    #[GetMapping("/users/{id}")]
    public function show(int $id): array
    {
        // 如果抛出 NotFoundException，会被下面的方法处理
        if ($id === 0) {
            throw new NotFoundException("User not found");
        }

        return ['id' => $id, 'name' => 'Test User'];
    }

    public function onNotFoundException(NotFoundException $e): array
    {
        return [
            'error' => $e->getMessage(),
        ];
    }
}
