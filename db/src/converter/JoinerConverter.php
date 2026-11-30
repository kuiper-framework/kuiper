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

namespace kuiper\db\converter;

use kuiper\db\metadata\ColumnInterface;

class JoinerConverter implements AttributeConverterInterface
{
    public function __construct(private readonly string $delimiter = '|', private readonly bool $around = false)
    {
    }

    public function convertToDatabaseColumn(mixed $attribute, ColumnInterface $column): mixed
    {
        if (!is_array($attribute)) {
            throw new \InvalidArgumentException('attribute should be array');
        }
        // implode 对元素做与 (string) 一致的转换，stringifyItem 复刻该语义
        $value = implode($this->delimiter, array_map(self::stringifyItem(...), $attribute));

        return $this->around ? $this->delimiter.$value.$this->delimiter : $value;
    }

    /**
     * 复刻 implode 元素转换（即 (string) 强转）的语义；
     * 数组和无法字符串化的对象在原实现中会告警或抛错，这里返回空串.
     */
    private static function stringifyItem(mixed $item): string
    {
        if (is_string($item)) {
            return $item;
        }
        if (is_scalar($item)) {
            return (string) $item;
        }
        if (null === $item) {
            return '';
        }

        return $item instanceof \Stringable ? $item->__toString() : '';
    }

    public function convertToEntityAttribute(mixed $dbData, ColumnInterface $column): mixed
    {
        if (!is_string($dbData)) {
            return [];
        }
        // 非 around 模式写入时不含首尾分隔符，读回时不能裁剪，否则会丢掉首尾的空元素
        if ($this->around) {
            $dbData = $this->stripAroundDelimiter($dbData);
        }
        if ('' === $dbData) {
            return [];
        }
        if ('' === $this->delimiter) {
            return [$dbData];
        }

        return explode($this->delimiter, $dbData);
    }

    /**
     * 去掉首尾各一个分隔符。
     *
     * 分隔符按「子串」处理（trim 的第二参是字符集，多字符分隔符会被逐字符裁剪），
     * 只去掉一个，保证 ['', 'a'] 之类的空元素能原样读回.
     */
    private function stripAroundDelimiter(string $value): string
    {
        if ('' === $this->delimiter) {
            return $value;
        }
        $length = strlen($this->delimiter);
        if (str_starts_with($value, $this->delimiter)) {
            $value = substr($value, $length);
        }
        if (str_ends_with($value, $this->delimiter)) {
            $value = substr($value, 0, -$length);
        }

        return $value;
    }
}
