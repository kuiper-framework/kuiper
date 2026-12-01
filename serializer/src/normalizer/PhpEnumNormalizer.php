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

use kuiper\helper\EnumHelper;
use kuiper\reflection\ReflectionTypeInterface;
use kuiper\serializer\exception\UnexpectedValueException;
use kuiper\serializer\NormalizerInterface;

class PhpEnumNormalizer implements NormalizerInterface
{
    /**
     * {@inheritdoc}
     */
    public function normalize(mixed $object): mixed
    {
        if ($object instanceof \UnitEnum) {
            return $object->name;
        }

        throw new \InvalidArgumentException('Expected Enum object, got '.gettype($object));
    }

    /**
     * {@inheritdoc}
     */
    public function denormalize(mixed $data, string|ReflectionTypeInterface $className): mixed
    {
        /** @var class-string<\UnitEnum> $class */
        $class = (string) $className;
        // 反序列化边界上的非法输入（未知枚举名、非 string/int 类型）不能
        // 静默返回 null：非可空属性会被置 null 让 TypeError 远离根因，
        // 可空属性被静默改写
        if (is_string($data)) {
            $enum = EnumHelper::tryFromName($class, $data);
            if (null === $enum) {
                try {
                    $enum = EnumHelper::tryFrom($class, $data);
                } catch (\InvalidArgumentException $e) {
                    // 纯（非 backed）枚举不支持按 backing value 查找：名称不存在
                    // 属于反序列化边界上的非法输入，抛本类声明的
                    // UnexpectedValueException，而不是泄漏全局 InvalidArgumentException
                    $enum = null;
                }
            }
        } elseif (is_int($data)) {
            $enum = EnumHelper::tryFrom($class, $data);
        } else {
            throw new UnexpectedValueException(sprintf('Cannot denormalize %s to enum %s', get_debug_type($data), $class));
        }

        if (null === $enum) {
            throw new UnexpectedValueException(sprintf('Unknown enum case "%s" for %s', $data, $class));
        }

        return $enum;
    }
}
