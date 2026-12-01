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

namespace kuiper\reflection\filter;

use kuiper\reflection\type\MapType;
use kuiper\reflection\TypeFilterInterface;

/**
 * Map 类型过滤器（array<K, V>）.
 *
 * 校验键与值类型；ArrayTypeFilter 只处理 ArrayType，MapType 无过滤器时
 * ReflectionType::isValid 会直接返回 true，导致值永不被校验。
 */
class MapTypeFilter implements TypeFilterInterface
{
    public function __construct(private readonly MapType $type)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function isValid(mixed $value): bool
    {
        if (!is_array($value)) {
            return false;
        }
        $keyType = $this->type->getKeyType();
        $valueType = $this->type->getValueType();
        foreach ($value as $key => $item) {
            if (!$keyType->isValid($key) || !$valueType->isValid($item)) {
                return false;
            }
        }

        return true;
    }

    /**
     * {@inheritDoc}
     *
     * @return array<mixed>
     */
    public function sanitize(mixed $value): array
    {
        if (!is_array($value)) {
            throw new \InvalidArgumentException(sprintf('Expected array, got %s', get_debug_type($value)));
        }

        $valueType = $this->type->getValueType();
        $result = [];
        foreach ($value as $key => $item) {
            $result[$key] = $valueType->sanitize($item);
        }

        return $result;
    }
}
