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

namespace kuiper\rpc\server;

/**
 * 根据方法签名校验 JSON-RPC 传入参数.
 *
 * 支持位置参数和命名参数，避免 ReflectionMethod::invokeArgs() 在弱类型模式下
 * 对参数做隐式转换。
 */
class RpcArgumentValidator
{
    /**
     * @param array<mixed> $arguments
     */
    public function validate(\ReflectionMethod $method, array $arguments): void
    {
        $params = $method->getParameters();
        $isPositional = array_is_list($arguments);
        $positionalIndex = 0;
        $hasVariadic = false;
        foreach ($params as $param) {
            if ($param->isVariadic()) {
                $hasVariadic = true;
                break;
            }
        }

        if (!$isPositional && !$hasVariadic) {
            $paramNames = array_map(static fn (\ReflectionParameter $param): string => $param->getName(), $params);
            foreach (array_keys($arguments) as $key) {
                if (!in_array($key, $paramNames, true)) {
                    throw new \TypeError(sprintf('Unknown named parameter $%s for %s::%s()', (string) $key, $method->getDeclaringClass()->getName(), $method->getName()));
                }
            }
        }

        foreach ($params as $param) {
            if ($param->isPassedByReference()) {
                // 引用参数是 TARS 的 out 参数：由服务端回填，调用方无需传值
                ++$positionalIndex;

                continue;
            }
            if ($param->isVariadic()) {
                $values = $isPositional
                    ? array_slice($arguments, $positionalIndex)
                    : (array) ($arguments[$param->getName()] ?? []);
                foreach ($values as $value) {
                    $this->assertType($param, $value, $method);
                }
                if ($isPositional) {
                    $positionalIndex = count($arguments);
                }
                continue;
            }

            $hasValue = $isPositional
                ? array_key_exists($positionalIndex, $arguments)
                : array_key_exists($param->getName(), $arguments);
            $value = $isPositional
                ? ($arguments[$positionalIndex] ?? null)
                : ($arguments[$param->getName()] ?? null);
            if ($isPositional) {
                ++$positionalIndex;
            }

            if (!$hasValue) {
                if (!$param->isDefaultValueAvailable()) {
                    throw $this->invalid($param, $method, 'missing required parameter');
                }
                continue;
            }

            if (null === $value) {
                if ($param->allowsNull()) {
                    continue;
                }
                throw $this->invalid($param, $method, 'null given');
            }

            $this->assertType($param, $value, $method);
        }

        if ($isPositional && !$hasVariadic && $positionalIndex < count($arguments)) {
            throw new \TypeError(sprintf('Too many arguments for %s::%s(), expected at most %d, %d given', $method->getDeclaringClass()->getName(), $method->getName(), count($params), count($arguments)));
        }
    }

    private function assertType(\ReflectionParameter $param, mixed $value, \ReflectionMethod $method): void
    {
        $type = $param->getType();
        if (null === $type || $this->matchesType($type, $value, $method)) {
            return;
        }

        throw $this->invalid($param, $method, get_debug_type($value).' given');
    }

    private function matchesType(\ReflectionType $type, mixed $value, \ReflectionMethod $method): bool
    {
        if ($type instanceof \ReflectionUnionType) {
            foreach ($type->getTypes() as $innerType) {
                if ($this->matchesType($innerType, $value, $method)) {
                    return true;
                }
            }

            return false;
        }

        if ($type instanceof \ReflectionIntersectionType) {
            foreach ($type->getTypes() as $innerType) {
                if (!$this->matchesType($innerType, $value, $method)) {
                    return false;
                }
            }

            return true;
        }

        if (!$type instanceof \ReflectionNamedType) {
            return true;
        }

        $typeName = $type->getName();
        if ($type->isBuiltin()) {
            return match ($typeName) {
                'mixed' => true,
                'null' => null === $value,
                'false' => false === $value,
                'true' => true === $value,
                'int' => is_int($value),
                'float' => is_float($value) || is_int($value),
                'string' => is_string($value),
                'bool' => is_bool($value),
                'array' => is_array($value),
                'object' => is_object($value),
                'iterable' => is_iterable($value),
                'callable' => is_callable($value),
                'void', 'never' => false,
                default => true,
            };
        }

        $parentClass = $method->getDeclaringClass()->getParentClass();
        $className = match ($typeName) {
            'self' => $method->getDeclaringClass()->getName(),
            'static' => $method->getDeclaringClass()->getName(),
            'parent' => false !== $parentClass ? $parentClass->getName() : '',
            default => $typeName,
        };

        if ('' === $className || !class_exists($className)) {
            return true;
        }

        return $value instanceof $className;
    }

    private function invalid(\ReflectionParameter $param, \ReflectionMethod $method, string $reason): \TypeError
    {
        return new \TypeError(sprintf(
            'Argument $%s passed to %s::%s() is invalid: %s',
            $param->getName(),
            $method->getDeclaringClass()->getName(),
            $method->getName(),
            $reason
        ));
    }
}
