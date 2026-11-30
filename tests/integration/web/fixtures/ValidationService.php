<?php

declare(strict_types=1);

namespace kuiper\integration\web\fixtures;

/**
 * 文档示例 ValidationService 类 - 用于测试控制器验证
 */
class ValidationService
{
    public function validate(array $data, array $rules): array
    {
        $errors = [];

        foreach ($rules as $field => $rule) {
            $rulesList = explode('|', $rule);
            foreach ($rulesList as $r) {
                if ($r === 'required' && empty($data[$field])) {
                    $errors[$field][] = "The {$field} field is required.";
                }
                if ($r === 'string' && isset($data[$field]) && !is_string($data[$field])) {
                    $errors[$field][] = "The {$field} must be a string.";
                }
                if ($r === 'email' && isset($data[$field]) && !filter_var($data[$field], FILTER_VALIDATE_EMAIL)) {
                    $errors[$field][] = "The {$field} must be a valid email.";
                }
                if (str_starts_with($r, 'min:')) {
                    $min = (int) substr($r, 4);
                    if (isset($data[$field]) && strlen((string) $data[$field]) < $min) {
                        $errors[$field][] = "The {$field} must be at least {$min} characters.";
                    }
                }
            }
        }

        return $errors;
    }
}
