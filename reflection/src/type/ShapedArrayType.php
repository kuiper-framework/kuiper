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

namespace kuiper\reflection\type;

use kuiper\reflection\ReflectionType;
use kuiper\reflection\ReflectionTypeInterface;

/**
 * 结构化数组类型.
 *
 * 表示具有已知键和类型的数组，例如: array{name: string, age: int}
 */
class ShapedArrayType extends ReflectionType
{
    public const KIND_ARRAY = 'array';
    public const KIND_LIST = 'list';
    public const KIND_NON_EMPTY_ARRAY = 'non-empty-array';
    public const KIND_NON_EMPTY_LIST = 'non-empty-list';

    /**
     * @param array<string|int, ReflectionTypeInterface> $fields         字段映射
     * @param array<string|int, bool>                    $optionalFields 可选字段映射
     * @param self::KIND_*                               $kind           数组类型
     */
    public function __construct(
        private readonly array $fields,
        private readonly array $optionalFields,
        private readonly string $kind = self::KIND_ARRAY,
        private readonly bool $sealed = true,
        bool $allowsNull = false,
    ) {
        parent::__construct($allowsNull);
    }

    /**
     * 获取所有字段.
     *
     * @return array<string|int, ReflectionTypeInterface>
     */
    public function getFields(): array
    {
        return $this->fields;
    }

    /**
     * 获取指定字段类型.
     *
     * @param string|int $name 字段名
     *
     * @return ReflectionTypeInterface|null
     */
    public function getField(string|int $name): ?ReflectionTypeInterface
    {
        return $this->fields[$name] ?? null;
    }

    /**
     * 检查字段是否存在.
     *
     * @param string|int $name 字段名
     */
    public function hasField(string|int $name): bool
    {
        return isset($this->fields[$name]);
    }

    /**
     * 检查字段是否可选.
     *
     * @param string|int $name 字段名
     */
    public function isFieldOptional(string|int $name): bool
    {
        return $this->optionalFields[$name] ?? false;
    }

    /**
     * 获取数组类型.
     *
     * @return self::KIND_*
     */
    public function getKind(): string
    {
        return $this->kind;
    }

    /**
     * 是否为 list 形状.
     */
    public function isList(): bool
    {
        return self::KIND_LIST === $this->kind || self::KIND_NON_EMPTY_LIST === $this->kind;
    }

    /**
     * 是否为封闭形状（不允许额外字段）.
     */
    public function isSealed(): bool
    {
        return $this->sealed;
    }

    /**
     * 检查是否为非空数组.
     */
    public function isNonEmpty(): bool
    {
        return self::KIND_NON_EMPTY_ARRAY === $this->kind || self::KIND_NON_EMPTY_LIST === $this->kind;
    }

    public function getName(): string
    {
        $fields = [];
        foreach ($this->fields as $key => $type) {
            $optional = $this->isFieldOptional($key) ? '?' : '';
            if (is_string($key)) {
                $fields[] = $key.$optional.': '.$type->getName();
            } else {
                // 列表类型只有类型
                $fields[] = $type->getName();
            }
        }

        $content = implode(', ', $fields);
        if (!$this->sealed) {
            $content .= ', ...';
        }

        return $this->kind.'{'.$content.'}';
    }

    protected function getDisplayString(): string
    {
        return $this->getName();
    }

    public function isArray(): bool
    {
        return true;
    }

    public function isCompound(): bool
    {
        return true;
    }

    public function isValid(mixed $value): bool
    {
        if (null === $value && $this->allowsNull()) {
            return true;
        }

        if (!is_array($value)) {
            return false;
        }

        // 检查非空约束
        if ($this->isNonEmpty() && empty($value)) {
            return false;
        }

        // 检查所有必需字段
        $requiredFieldCount = 0;
        foreach ($this->fields as $key => $type) {
            if ($this->isFieldOptional($key) && !array_key_exists($key, $value)) {
                continue;
            }
            ++$requiredFieldCount;
            if (!array_key_exists($key, $value)) {
                return false;
            }
            if (!$type->isValid($value[$key])) {
                return false;
            }
        }

        // 如果密封，不允许额外字段
        if ($this->sealed) {
            return count($value) === $requiredFieldCount;
        }

        return true;
    }

    public function equals(ReflectionTypeInterface $other): bool
    {
        if (!parent::equals($other)) {
            return false;
        }

        if (!$other instanceof self) {
            return false;
        }

        if ($this->kind !== $other->kind || $this->sealed !== $other->sealed) {
            return false;
        }

        if (count($this->fields) !== count($other->fields)) {
            return false;
        }

        foreach ($this->fields as $key => $type) {
            if (!$other->hasField($key)) {
                return false;
            }
            if ($this->isFieldOptional($key) !== $other->isFieldOptional($key)) {
                return false;
            }
            $otherType = $other->getField($key);
            if (!$otherType instanceof ReflectionTypeInterface || !$type->equals($otherType)) {
                return false;
            }
        }

        return true;
    }
}
