<?php

declare(strict_types=1);

namespace kuiper\integration\web\fixtures;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\ErrorHandler;

/**
 * 文档示例 FormController 类 - 用于测试多个异常类型处理
 */
#[Controller]
#[ErrorHandler([
    ValidationException::class,
    BadRequestException::class,
])]
class ErrorHandlerFormController
{
    public function onException(\Exception $e): array
    {
        if ($e instanceof ValidationException) {
            return [
                'error' => 'validation',
                'messages' => $e->getErrors(),
            ];
        }

        if ($e instanceof BadRequestException) {
            return [
                'error' => 'bad_request',
                'message' => $e->getMessage(),
            ];
        }

        return ['error' => 'unknown'];
    }
}
