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

namespace kuiper\db\attribute;

/**
 * @deprecated v0.9 起枚举转换由 PhpEnumConverter 依据 \UnitEnum 自动识别，
 *             该标记属性不再被读取，加了也不生效。
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class Enumerated implements Attribute
{
    public const ORDINAL = 'ORDINAL';
    public const STRING = 'STRING';

    public function __construct(private readonly string $value = self::ORDINAL)
    {
    }

    /**
     * @deprecated 该类不再被框架读取，返回值仅用于兼容旧代码；
     *             请勿在新实体中使用 #[Enumerated]
     */
    public function getValue(): string
    {
        return $this->value;
    }
}
