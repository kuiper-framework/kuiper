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

namespace kuiper\db\criteria;

class Sort
{
    public const ASC = 'ASC';

    public const DESC = 'DESC';

    /**
     * Sort constructor.
     */
    private function __construct(
        private readonly string $column,
        private readonly string $direction = self::ASC,
    ) {
        // direction 会拼进 ORDER BY 表达式，必须收敛为白名单内的常量，
        // 防止外部输入（如 query string 的排序参数）注入 SQL
        if (!in_array($direction, [self::ASC, self::DESC], true)) {
            throw new \InvalidArgumentException(sprintf('Invalid sort direction "%s", expected "%s" or "%s"', $direction, self::ASC, self::DESC));
        }
    }

    public static function of(string $column, string $direction = self::ASC): Sort
    {
        return new self($column, strtoupper($direction));
    }

    public static function ascend(string $column): Sort
    {
        return new self($column, self::ASC);
    }

    public static function descend(string $column): Sort
    {
        return new self($column, self::DESC);
    }

    public function getColumn(): string
    {
        return $this->column;
    }

    public function getDirection(): string
    {
        return $this->direction;
    }

    public function __toString(): string
    {
        return $this->column.' '.$this->direction;
    }
}
