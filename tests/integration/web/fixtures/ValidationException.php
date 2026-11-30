<?php

declare(strict_types=1);

namespace kuiper\integration\web\fixtures;

use InvalidArgumentException;

/**
 * 文档示例 ValidationException 类 - 用于测试
 */
class ValidationException extends InvalidArgumentException
{
    private array $errors;

    public function __construct(array $errors)
    {
        parent::__construct('Validation failed');
        $this->errors = $errors;
    }

    public function getErrors(): array
    {
        return $this->errors;
    }
}
