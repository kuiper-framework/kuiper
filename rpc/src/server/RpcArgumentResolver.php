<?php

declare(strict_types=1);

namespace kuiper\rpc\server;

use kuiper\reflection\ReflectionDocBlockFactoryInterface;
use kuiper\reflection\ReflectionType;
use kuiper\reflection\ReflectionTypeInterface;
use kuiper\reflection\type\ArrayType;
use kuiper\reflection\type\MapType;
use kuiper\serializer\NormalizerInterface;

/**
 * 按方法签名把 JSON-RPC 传入的数组参数反序列化成 DTO.
 *
 * 与 v0.8 的 JsonRpcServerMethodFactory 行为一致：优先使用 @param 声明的类型，
 * 没有 docblock 时回退到反射类型。标量、已实例化的对象和 array 参数保持不变。
 */
final class RpcArgumentResolver
{
    public function __construct(
        private readonly NormalizerInterface $normalizer,
        private readonly ?ReflectionDocBlockFactoryInterface $docBlockFactory = null,
    ) {
    }

    /**
     * @param array<int|string, mixed> $arguments
     *
     * @return array<int|string, mixed>
     */
    public function resolve(\ReflectionMethod $method, array $arguments): array
    {
        if ([] === $arguments) {
            return $arguments;
        }

        $types = $this->getParameterTypes($method);
        $isPositional = array_is_list($arguments);
        $positionalIndex = 0;
        $resolved = $arguments;

        foreach ($method->getParameters() as $param) {
            if ($param->isVariadic()) {
                break;
            }

            if ($isPositional) {
                $key = $positionalIndex++;
                if (!array_key_exists($key, $arguments)) {
                    continue;
                }
            } else {
                $key = $param->getName();
                if (!array_key_exists($key, $arguments)) {
                    continue;
                }
            }

            $value = $arguments[$key];
            if (!is_array($value)) {
                continue;
            }

            $type = $types[$param->getName()] ?? $this->reflectionType($param);
            if (null === $type || !$this->needsDenormalize($type)) {
                continue;
            }

            $resolved[$key] = $this->normalizer->denormalize($value, $type);
        }

        return $resolved;
    }

    /**
     * @return array<string, ReflectionTypeInterface>
     */
    private function getParameterTypes(\ReflectionMethod $method): array
    {
        if (null === $this->docBlockFactory) {
            return [];
        }

        try {
            return $this->docBlockFactory->createMethodDocBlock($method)->getParameterTypes();
        } catch (\InvalidArgumentException|\RuntimeException) {
            // docblock 解析失败时退化为反射类型；只捕获解析器可能抛出的两类异常
            // （ReflectionDocBlockFactory 会抛 RuntimeException），避免吞掉其他程序错误
            return [];
        }
    }

    private function reflectionType(\ReflectionParameter $param): ?ReflectionTypeInterface
    {
        $type = $param->getType();
        if (!$type instanceof \ReflectionNamedType || $type->isBuiltin()) {
            return null;
        }

        return ReflectionType::fromPhpType($type);
    }

    /**
     * 只对类类型和元素类型已知的数组做反序列化，标量/未知类型保持原样.
     */
    private function needsDenormalize(ReflectionTypeInterface $type): bool
    {
        if ($type->isClass()) {
            return true;
        }
        if ($type instanceof ArrayType) {
            return !$type->getValueType()->isUnknown();
        }
        if ($type instanceof MapType) {
            return !$type->getValueType()->isUnknown();
        }

        return false;
    }
}
