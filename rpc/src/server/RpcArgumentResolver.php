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
 * 没有 docblock 时回退到反射类型。标量、已实例化的对象和 array 参数保持不变；
 * enum 参数的标量值（枚举名或 backing value）按方法签名还原成枚举实例。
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
                // 标量里只有 enum 需要还原：v0.8 对每个参数调 denormalize，enum 的
                // 名字/backing value 字符串在 0.9 原样透传会被 validator 拒成 -32602
                if (is_string($value) || is_int($value)) {
                    $enumClass = $this->enumClass($param);
                    if (null !== $enumClass) {
                        $resolved[$key] = $this->normalizer->denormalize($value, $enumClass);
                    }
                }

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

    /**
     * 参数声明的类型是否是 enum，只认方法签名的原生类型.
     *
     * docblock 的 @param 可能把 enum 参数写成 string/int（tars-gen 生成的
     * servant 常见），按 docblock 判断会漏还原；原生类型是唯一可靠的依据。
     *
     * 联合类型只处理「enum + null」：含其他成员（AuthType|string、AuthType|User）
     * 时原值本身可能合法，保持原样交给 validator。
     *
     * @return class-string<\UnitEnum>|null
     */
    private function enumClass(\ReflectionParameter $param): ?string
    {
        $type = $param->getType();
        if ($type instanceof \ReflectionNamedType) {
            return $this->enumClassOfNamedType($type);
        }
        if ($type instanceof \ReflectionUnionType) {
            $enumClass = null;
            foreach ($type->getTypes() as $subType) {
                if (!$subType instanceof \ReflectionNamedType) {
                    return null;
                }
                if ('null' === $subType->getName()) {
                    continue;
                }
                $class = $this->enumClassOfNamedType($subType);
                if (null === $class || null !== $enumClass) {
                    return null;
                }
                $enumClass = $class;
            }

            return $enumClass;
        }

        return null;
    }

    /**
     * @return class-string<\UnitEnum>|null
     */
    private function enumClassOfNamedType(\ReflectionNamedType $type): ?string
    {
        if ($type->isBuiltin() || !enum_exists($type->getName())) {
            return null;
        }

        /** @var class-string<\UnitEnum> $className */
        $className = $type->getName();

        return $className;
    }
}
