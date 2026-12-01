<?php

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace kuiper\serializer\adapter\valinor;

/**
 * Exception Converter for Valinor Mapper.
 *
 * Transforms base64 encoded JSON data back to Exception objects.
 */
class ExceptionConverter
{
    public function __invoke(mixed $value, callable $next): mixed
    {
        // 如果不是字符串，交给下一个处理器
        if (!is_string($value)) {
            return $next($value);
        }

        // 尝试解码 base64
        $decoded = base64_decode($value, true);
        if (false === $decoded) {
            return $next($value);
        }

        // 尝试解析 JSON
        try {
            $exceptionData = json_decode($decoded, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $next($value);
        }

        // 验证数据结构
        if (!is_array($exceptionData) || !isset($exceptionData['class'])) {
            return $next($value);
        }

        return $this->reconstructException($exceptionData);
    }

    /**
     * @param array<mixed> $data
     */
    private function reconstructException(array $data): \Exception
    {
        $className = $data['class'] ?? null;
        if (!is_string($className)) {
            throw new \InvalidArgumentException('Exception class name must be a string');
        }
        $message = $data['message'] ?? '';
        $code = $data['code'] ?? 0;
        // payload 可能被篡改，构造前校验参数类型
        if (!is_string($message)) {
            throw new \InvalidArgumentException('Invalid exception payload: message must be a string');
        }
        if (!is_int($code)) {
            throw new \InvalidArgumentException('Invalid exception payload: code must be an integer');
        }

        // 验证类是否存在
        if (!class_exists($className) && !interface_exists($className)) {
            throw new \InvalidArgumentException("Class '$className' does not exist");
        }

        // 构造前把关：payload 里的任意存在类都会先执行构造器，
        // 必须在实例化前确认它确实是异常类型
        if (!is_a($className, \Exception::class, true)) {
            throw new \InvalidArgumentException("Class '$className' is not an Exception");
        }

        try {
            return new $className($message, $code);
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException("Failed to reconstruct exception $className: ".$e->getMessage());
        }
    }
}
