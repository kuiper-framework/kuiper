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

/**
 * 类型验证代码生成器.
 *
 * 将类型检查逻辑编译为 PHP 代码字符串
 */
class TypeValidationCodeGenerator
{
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
        assert($type instanceof ArrayType);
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
        assert($type instanceof CompositeType);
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
        assert($type instanceof ClassType);

        return '$value instanceof \\'.$type->getName();
    }
}
