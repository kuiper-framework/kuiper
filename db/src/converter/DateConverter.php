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

class DateConverter extends AbstractDateTimeConverter
{
    protected function format(\DateTimeInterface $attribute): string
    {
        // 委托工厂而非硬编码格式，注入的 DateTimeFactoryInterface 对日期列同样生效
        return $this->dateTimeFactory->dateToString($attribute);
    }
}
