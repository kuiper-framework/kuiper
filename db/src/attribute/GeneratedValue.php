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

#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class GeneratedValue implements Attribute
{
    /**
     * 自动生成策略（数据库自增）。目前只实现这一种，其它取值在构造期显式拒绝，
     * 避免拼错的策略值静默等价于 AUTO.
     */
    public const AUTO = 'AUTO';

    public function __construct(private readonly string $type = self::AUTO)
    {
        if (self::AUTO !== $type) {
            throw new \InvalidArgumentException(sprintf('Unsupported generation strategy "%s", only AUTO is implemented', $type));
        }
    }

    /**
     * @return string
     */
    public function getType(): string
    {
        return $this->type;
    }
}
