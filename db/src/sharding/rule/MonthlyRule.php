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

namespace kuiper\db\sharding\rule;

class MonthlyRule extends AbstractRule
{
    /**
     * @param \DateTimeZone $timezone 固定时区，避免依赖 date_default_timezone_get()
     *                                导致同一日期在不同节点算出不同分片
     */
    public function __construct(string $field, private readonly \DateTimeZone $timezone = new \DateTimeZone('UTC'))
    {
        parent::__construct($field);
    }

    protected function getPartitionFor(mixed $value): string
    {
        if (!is_string($value)) {
            throw new \InvalidArgumentException('Sharding field value must be a date string, got '.get_debug_type($value));
        }

        try {
            // 无时区字符串按注入时区解释，带时区字符串统一换算到注入时区，
            // 保证同一输入在任何节点、任何 date_default_timezone 下都落同一分片
            return (new \DateTimeImmutable($value, $this->timezone))
                ->setTimezone($this->timezone)
                ->format('ym');
        } catch (\Exception $e) {
            throw new \InvalidArgumentException("Invalid date '$value'", 0, $e);
        }
    }
}
