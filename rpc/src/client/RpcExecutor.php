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

namespace kuiper\rpc\client;

use kuiper\reflection\ReflectionDocBlockFactoryInterface;
use kuiper\reflection\ReflectionType;
use kuiper\reflection\ReflectionTypeInterface;
use kuiper\reflection\type\ArrayType;
use kuiper\reflection\type\CompositeType;
use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\middleware\MiddlewareSupport;
use kuiper\serializer\Serializer;
use kuiper\serializer\SerializerInterface;

class RpcExecutor implements RpcExecutorInterface
{
    use MiddlewareSupport;

    /**
     * @param array<int, \kuiper\rpc\middleware\MiddlewareInterface> $middlewares
     */
    public function __construct(
        private readonly RequestHandlerInterface $requestHandler,
        private readonly RpcRequestInterface $request,
        array $middlewares = [],
        private readonly ?SerializerInterface $serializer = null,
        private readonly ?ReflectionDocBlockFactoryInterface $reflectionDocBlockFactory = null,
    ) {
        $this->middlewares = $middlewares;
    }

    public function execute(): mixed
    {
        $response = $this->buildMiddlewareStack($this->requestHandler)->handle($this->request);

        $error = $response->getError();
        if (null !== $error) {
            throw $error;
        }

        $result = $response->getResult();
        // TARS 协议按参数名返回（"": 返回值，"total": ...），此时 result[0] 不存在
        $value = $result[''] ?? ($result[0] ?? null);

        return $this->denormalizeResult($value);
    }

    public function executeAll(): array
    {
        $response = $this->buildMiddlewareStack($this->requestHandler)->handle($this->request);

        $error = $response->getError();
        if (null !== $error) {
            throw $error;
        }

        return $this->denormalizeResults($response->getResult());
    }

    /**
     * 按方法签名逐个反序列化 [返回值, ...out 参数].
     *
     * @param array<int|string, mixed> $result
     *
     * @return array<int|string, mixed>
     */
    private function denormalizeResults(array $result): array
    {
        // 类型表的键：'' 为返回值，其余是 out 参数名（按声明顺序）
        $types = $this->getResultTypes();

        if (array_is_list($result)) {
            // 按位置返回：[返回值, out1, out2]
            $ordered = $result;
            $typesByIndex = array_values($types);
        } else {
            // 按参数名返回：{"": 返回值, "errorMsg": ...}
            // 按方法声明顺序排列，不依赖报文里键的顺序；报文未给出的补 null
            $ordered = [];
            foreach ($types as $name => $type) {
                $ordered[] = $this->denormalizeByType($result[$name] ?? null, $type);
                unset($result[$name]);
            }
            // 报文里多出的未知键，按出现顺序原样追加
            foreach ($result as $value) {
                $ordered[] = $value;
            }

            return $ordered;
        }

        $denormalized = [];
        foreach ($ordered as $i => $value) {
            $denormalized[] = $this->denormalizeByType($value, $typesByIndex[$i] ?? null);
        }

        return $denormalized;
    }

    /**
     * 返回值与 out 参数的类型表：'' 为返回值，其余键是 out 参数名（按声明顺序）.
     *
     * @return array<string, ReflectionTypeInterface>
     */
    private function getResultTypes(): array
    {
        $method = $this->request->getRpcMethod();
        $target = $method->getTarget();
        if (!is_object($target)) {
            return [];
        }

        $refClass = new \ReflectionClass($target);
        $methodName = $method->getMethodName();
        if (!$refClass->hasMethod($methodName)) {
            return [];
        }
        $reflectionMethod = $refClass->getMethod($methodName);

        $types = ['' => $this->getReturnType() ?? ReflectionType::parse('mixed')];

        $docParamTypes = [];
        if (null !== $this->reflectionDocBlockFactory) {
            try {
                $docParamTypes = $this->reflectionDocBlockFactory
                    ->createMethodDocBlock($reflectionMethod)
                    ->getParameterTypes();
            } catch (\Throwable) {
                $docParamTypes = [];
            }
        }

        foreach ($reflectionMethod->getParameters() as $parameter) {
            if ($parameter->isPassedByReference()) {
                $types[$parameter->getName()] = $this->resolveParameterType($parameter, $docParamTypes);
            }
        }

        return $types;
    }

    /**
     * @param array<string, ReflectionTypeInterface> $docParamTypes
     */
    private function resolveParameterType(\ReflectionParameter $parameter, array $docParamTypes): ReflectionTypeInterface
    {
        $docType = $docParamTypes[$parameter->getName()] ?? null;
        if (null !== $docType && !$docType->isUnknown()) {
            return $docType;
        }

        return ReflectionType::fromPhpType($parameter->getType());
    }

    private function denormalizeByType(mixed $value, ?ReflectionTypeInterface $type): mixed
    {
        if (null === $type) {
            return $value;
        }

        return $this->denormalizeValue($value, $type);
    }

    /**
     * 按指定的类型反序列化单个值.
     */
    private function denormalizeValue(mixed $value, ReflectionTypeInterface $returnType): mixed
    {
        if ($returnType->isUnknown()) {
            return $value;
        }

        // void / 伪类型 → 返回 null
        if ($returnType->isPseudo() || 'void' === $returnType->getName()) {
            return null;
        }

        // nullable 且值为 null → 返回 null
        if ($returnType->allowsNull() && null === $value) {
            return null;
        }

        // 标量类型 → 直接返回
        if ($returnType->isScalar()) {
            return $value;
        }

        // 数组类型 (Order[], int[]) → 反序列化每个元素
        if ($returnType->isArray()) {
            return $this->denormalizeArray($value, $returnType);
        }

        // 复合类型 (Order|null, Order[]|null) → 逐类型尝试
        if ($returnType instanceof CompositeType) {
            return $this->denormalizeComposite($value, $returnType);
        }

        // 类类型 → Serializer::denormalize
        if ($returnType->isClass()) {
            $serializer = $this->serializer ?? new Serializer();

            return $serializer->denormalize($value, $returnType->getName());
        }

        return $value;
    }

    private function denormalizeResult(mixed $value): mixed
    {
        $returnType = $this->getReturnType();
        if (null === $returnType) {
            return $value;
        }

        // void / 伪类型 → 返回 null
        if ($returnType->isPseudo() || 'void' === $returnType->getName()) {
            return null;
        }

        // nullable 且值为 null → 返回 null
        if ($returnType->allowsNull() && null === $value) {
            return null;
        }

        // 标量类型 → 直接返回
        if ($returnType->isScalar()) {
            return $value;
        }

        // 数组类型 (Order[], int[]) → 反序列化每个元素
        if ($returnType->isArray()) {
            return $this->denormalizeArray($value, $returnType);
        }

        // 复合类型 (Order|null, Order[]|null) → 逐类型尝试
        if ($returnType instanceof CompositeType) {
            return $this->denormalizeComposite($value, $returnType);
        }

        // 类类型 → Serializer::denormalize
        if ($returnType->isClass()) {
            $serializer = $this->serializer ?? new Serializer();

            return $serializer->denormalize($value, $returnType->getName());
        }

        return $value;
    }

    private function getReturnType(): ?ReflectionTypeInterface
    {
        $method = $this->request->getRpcMethod();
        $target = $method->getTarget();
        $methodName = $method->getMethodName();
        if (!$target || !is_object($target)) {
            return null;
        }

        $refClass = new \ReflectionClass($target);
        if (!$refClass->hasMethod($methodName)) {
            return null;
        }

        if ($this->reflectionDocBlockFactory) {
            return $this->reflectionDocBlockFactory
                ->createMethodDocBlock($refClass->getMethod($methodName))
                ->getReturnType();
        }

        // Fallback: 使用 PHP 原生反射
        $phpReturnType = $refClass->getMethod($methodName)->getReturnType();
        if (null === $phpReturnType) {
            return null;
        }

        return ReflectionType::fromPhpType($phpReturnType);
    }

    /**
     * @return array<mixed>
     */
    private function denormalizeArray(mixed $value, ReflectionTypeInterface $arrayType): array
    {
        if (!is_array($value)) {
            return [];
        }
        // 支持 ArrayType (T[]) — 两者都满足 isArray()
        $elementType = $arrayType instanceof ArrayType
            ? $arrayType->getValueType()
            : ReflectionType::parse('mixed');
        $result = [];
        $serializer = $this->serializer ?? new Serializer();
        foreach ($value as $item) {
            $result[] = $elementType->isClass()
                ? $serializer->denormalize($item, $elementType->getName())
                : $item;
        }

        return $result;
    }

    private function denormalizeComposite(mixed $value, CompositeType $compositeType): mixed
    {
        $serializer = $this->serializer ?? new Serializer();
        foreach ($compositeType->getTypes() as $subType) {
            if ($subType->isNull() && null === $value) {
                return null;
            }
            if ($subType->isArray() && null !== $value) {
                return $this->denormalizeArray($value, $subType);
            }
            if ($subType->isClass() && null !== $value) {
                return $serializer->denormalize($value, $subType->getName());
            }
            if ($subType->isScalar() && null !== $value) {
                return $value;
            }
        }

        return $value;
    }
}
