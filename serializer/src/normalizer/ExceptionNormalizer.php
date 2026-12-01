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

namespace kuiper\serializer\normalizer;

use kuiper\reflection\ReflectionTypeInterface;
use kuiper\serializer\exception\UnexpectedValueException;
use kuiper\serializer\NormalizerInterface;

class ExceptionNormalizer implements NormalizerInterface
{
    /**
     * {@inheritdoc}
     */
    public function normalize(mixed $object): mixed
    {
        $exception = $object;

        if ($exception instanceof \Throwable) {
            $data = self::payload($exception);
        } else {
            // 非 Throwable 对象/其他类型，尽量提取可用信息
            $data = [
                'class' => is_object($exception) ? get_class($exception) : get_debug_type($exception),
                'message' => is_object($exception) && method_exists($exception, 'getMessage') ? $exception->getMessage() : '',
                'code' => is_object($exception) && method_exists($exception, 'getCode') ? $exception->getCode() : 0,
            ];
        }

        // 使用 base64 编码 JSON 字符串
        $json = json_encode($data);

        return base64_encode(false === $json ? '' : $json);
    }

    /**
     * 构造异常 payload（Kuiper/Valinor 两条序列化路径共用）.
     *
     * 不输出 file/line：异常会随 RPC 响应下发，泄露服务器绝对路径。
     *
     * @return array{class: string, message: string, code: int|string}
     */
    public static function payload(\Throwable $exception): array
    {
        return [
            'class' => get_class($exception),
            'message' => $exception->getMessage(),
            'code' => $exception->getCode(),
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function denormalize(mixed $data, string|ReflectionTypeInterface $className): mixed
    {
        if (!is_string($data)) {
            throw new UnexpectedValueException('Bad exception data: '.json_encode($data));
        }

        // 解码 base64 并解析 JSON
        $decoded = base64_decode($data, true);
        if (false === $decoded) {
            throw new UnexpectedValueException('Failed to decode base64 data');
        }

        try {
            $exceptionData = json_decode($decoded, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new UnexpectedValueException('Invalid exception data format: '.$e->getMessage(), 0, $e);
        }

        if (!is_array($exceptionData)) {
            throw new UnexpectedValueException('Invalid exception data format');
        }

        // 验证数据结构
        if (!isset($exceptionData['class'])) {
            throw new UnexpectedValueException('Missing class name in exception data');
        }

        $exceptionClass = $exceptionData['class'] ?? null;
        if (!is_string($exceptionClass) || (!class_exists($exceptionClass) && !interface_exists($exceptionClass))) {
            throw new UnexpectedValueException('Exception class "'.(is_string($exceptionClass) ? $exceptionClass : get_debug_type($exceptionClass)).'" does not exist');
        }

        // 如果就是目标异常类型，尝试重建异常
        $targetClass = is_string($className) ? $className : \Exception::class;
        if (is_a($exceptionClass, $targetClass, true)) {
            return $this->reconstructException($exceptionData);
        }

        // 如果目标类型是 Exception 的父类，返回重建的异常
        if (is_a($exceptionClass, \Exception::class, true)) {
            return $this->reconstructException($exceptionData);
        }

        throw new UnexpectedValueException("Cannot convert $exceptionClass to $className");
    }

    /**
     * 从数据重建异常对象.
     *
     * @param array<mixed> $data
     */
    private function reconstructException(array $data): \Exception
    {
        $className = $data['class'] ?? null;
        if (!is_string($className)) {
            throw new UnexpectedValueException('Exception class name must be a string');
        }
        $message = $data['message'] ?? '';
        $code = $data['code'] ?? 0;

        try {
            // 尝试使用标准 Exception 构造函数创建异常实例
            // Exception::__construct(string $message = "", int $code = 0, ?Throwable $previous = null)
            $exception = new $className($message, $code);
            if (!$exception instanceof \Exception) {
                throw new UnexpectedValueException("Class '$className' is not an Exception");
            }

            return $exception;
        } catch (\TypeError $e) {
            throw new UnexpectedValueException("Failed to reconstruct exception $className: ".$e->getMessage());
        }
    }
}
