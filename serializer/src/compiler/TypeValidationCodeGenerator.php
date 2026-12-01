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

namespace kuiper\serializer\compiler;

use kuiper\reflection\ReflectionTypeInterface;
use kuiper\reflection\type\ArrayType;
use kuiper\reflection\type\ClassType;
use kuiper\reflection\type\CompositeType;
use kuiper\reflection\type\MapType;
use kuiper\reflection\type\NullType;

/**
 * 类型验证代码生成器.
 *
 * 将类型检查逻辑编译为 PHP 代码字符串
 */
class TypeValidationCodeGenerator
{
    /**
     * 生成类型校验闭包（推荐入口）.
     *
     * 直接在 PHP 内组合校验逻辑，不经"生成字符串 -> 正则白名单 -> 临时文件
     * require"链路——该链路对类在首位的联合类型（Foo|Bar）会误杀，且临时
     * 文件写入存在可预测路径的安全风险。
     */
    public function generateValidator(ReflectionTypeInterface $type): callable
    {
        if ($type instanceof MapType) {
            return $this->generateMapValidator($type);
        }

        // NullType 必须单独判定：没有分支时它会落到最后的「恒真」兜底，
        // 含 null 的联合类型（int|string|null）验证恒为 true，任何值都放行
        if ($type instanceof NullType) {
            return static fn (mixed $value): bool => null === $value;
        }

        if ($type->isScalar()) {
            return match ($type->getName()) {
                'int' => static fn (mixed $value): bool => is_int($value) || (is_string($value) && 1 === preg_match('/^-?\d+$/', $value)),
                'float' => static fn (mixed $value): bool => is_float($value) || is_numeric($value),
                'string' => static fn (mixed $value): bool => is_string($value),
                'bool' => static fn (mixed $value): bool => is_bool($value) || '1' === $value || '0' === $value || 1 === $value || 0 === $value,
                default => static fn (mixed $value): bool => true,
            };
        }

        if ($type->isArray()) {
            if (!$type instanceof ArrayType) {
                // MapType 已在前面单独处理，其余 isArray 类型只保证"是数组"
                return static fn (mixed $value): bool => is_array($value);
            }
            $elementType = $type->getValueType();
            // 数组元素是对象时，元素结构由 denormalize 阶段验证，
            // 这里只校验外层是数组（原始 JSON 元素是 array 而不是对象实例）
            if ($elementType->isClass() || $elementType->isUnknown()) {
                return static fn (mixed $value): bool => is_array($value);
            }

            $elementValidator = $this->generateValidator($elementType);

            return static function (mixed $value) use ($elementValidator): bool {
                if (!is_array($value)) {
                    return false;
                }
                foreach ($value as $item) {
                    if (!$elementValidator($item)) {
                        return false;
                    }
                }

                return true;
            };
        }

        if ($type->isComposite()) {
            if (!$type instanceof CompositeType) {
                return static fn (mixed $value): bool => true;
            }
            $validators = [];
            foreach ($type->getTypes() as $subType) {
                $validators[] = $this->generateValidator($subType);
            }

            return static function (mixed $value) use ($validators): bool {
                foreach ($validators as $validator) {
                    if ($validator($value)) {
                        return true;
                    }
                }

                return false;
            };
        }

        if ($type->isClass()) {
            if (!$type instanceof ClassType) {
                return static fn (mixed $value): bool => true;
            }
            $className = $type->getName();

            return static fn (mixed $value): bool => $value instanceof $className;
        }

        return static fn (mixed $value): bool => true;
    }

    /**
     * @deprecated 0.9 使用 {@see generateValidator()} 生成的闭包。本方法返回的
     *             代码字符串依赖 CompiledTypeValidator 的白名单匹配，该机制无法
     *             匹配类在首位的联合类型组合条件，已随代码编译链路一并废弃。
     */
    public function generate(ReflectionTypeInterface $type): string
    {
        if ($type->isScalar()) {
            return $this->generateScalarValidator($type);
        }

        if ($type->isArray()) {
            return $this->generateArrayValidator($type);
        }

        if ($type->isComposite()) {
            return $this->generateCompositeValidator($type);
        }

        if ($type->isClass()) {
            return $this->generateClassValidator($type);
        }

        return 'true';
    }

    private function generateMapValidator(MapType $type): callable
    {
        // 与 ArrayType 分支一致：元素（值）是类类型或 mixed 时，元素结构
        // 由 denormalize 阶段验证——原始 JSON 元素是 array 而不是对象实例，
        // 逐元素 instanceof 校验会把合法载荷误杀
        $valueType = $type->getValueType();
        if ($valueType->isClass() || $valueType->isUnknown()) {
            return static fn (mixed $value): bool => is_array($value);
        }

        $keyValidator = $this->generateValidator($type->getKeyType());
        $valueValidator = $this->generateValidator($valueType);

        return static function (mixed $value) use ($keyValidator, $valueValidator): bool {
            if (!is_array($value)) {
                return false;
            }
            foreach ($value as $key => $item) {
                if (!$keyValidator($key) || !$valueValidator($item)) {
                    return false;
                }
            }

            return true;
        };
    }

    private function generateScalarValidator(ReflectionTypeInterface $type): string
    {
        $typeName = $type->getName();

        return match ($typeName) {
            'int' => 'is_int($value) || (is_string($value) && preg_match("/^-?\d+$/", $value))',
            'float' => 'is_float($value) || is_numeric($value)',
            'string' => 'is_string($value)',
            'bool' => 'is_bool($value) || ($value === "1" || $value === "0" || $value === 1 || $value === 0)',
            default => 'true',
        };
    }

    /**
     * @param ReflectionTypeInterface $type
     */
    private function generateArrayValidator(ReflectionTypeInterface $type): string
    {
        if (!$type instanceof ArrayType) {
            // MapType 也 isArray()，静默当 ArrayType 处理会丢掉 key 类型
            throw new \InvalidArgumentException(sprintf('Expected ArrayType, got %s', get_debug_type($type)));
        }
        $elementType = $type->getValueType();
        // 数组元素是对象时，元素结构由 denormalize 阶段验证，
        // 这里只校验外层是数组（原始 JSON 元素是 array 而不是对象实例）
        if ($elementType->isClass()) {
            return 'is_array($value)';
        }
        if (!$elementType->isUnknown()) {
            $elementValidator = $this->generate($elementType);
            // Replace $value with $item for use inside the array_reduce closure
            $elementValidator = str_replace('$value', '$item', $elementValidator);

            // 生成内联的数组元素验证代码
            return 'is_array($value) && array_reduce($value, function($carry, $item) { return $carry && ('.$elementValidator.'); }, true)';
        }

        return 'is_array($value)';
    }

    /**
     * @param ReflectionTypeInterface $type
     */
    private function generateCompositeValidator(ReflectionTypeInterface $type): string
    {
        if (!$type instanceof CompositeType) {
            throw new \InvalidArgumentException(sprintf('Expected CompositeType, got %s', get_debug_type($type)));
        }
        $validators = [];
        foreach ($type->getTypes() as $subType) {
            $validators[] = $this->generate($subType);
        }

        return implode(' || ', $validators);
    }

    /**
     * @param ReflectionTypeInterface $type
     */
    private function generateClassValidator(ReflectionTypeInterface $type): string
    {
        if (!$type instanceof ClassType) {
            throw new \InvalidArgumentException(sprintf('Expected ClassType, got %s', get_debug_type($type)));
        }

        return '$value instanceof \\'.$type->getName();
    }
}
