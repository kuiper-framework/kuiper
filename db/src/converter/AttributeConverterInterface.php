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

interface AttributeConverterInterface
{
    /**
     * Converts the value stored in the entity attribute into the
     * data representation to be stored in the database.
     *
     * @param mixed $attribute the entity attribute value to be converted
     *
     * @return mixed the converted data to be stored in the database column
     */
    public function convertToDatabaseColumn(mixed $attribute, ColumnInterface $column): mixed;

    /**
     * Converts the data stored in the database column into the
     * value to be stored in the entity attribute.
     *
     * 读取路径不允许静默失败：无法解析/映射的数据库值必须抛
     * InvalidArgumentException（附列名与原值），否则「转换失败」与
     * 「列本来就是 NULL」不可区分，最终演变成保存时清列的数据丢失。
     *
     * @param mixed $dbData the data from the database column to be converted
     *
     * @return mixed the converted value to be stored in the entity attribute
     */
    public function convertToEntityAttribute(mixed $dbData, ColumnInterface $column): mixed;
}
