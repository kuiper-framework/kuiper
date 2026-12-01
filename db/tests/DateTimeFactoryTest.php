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

namespace kuiper\db\tests;

use Carbon\CarbonImmutable;
use kuiper\db\CarbonDateTimeFactory;
use kuiper\db\DateTimeFactory;
use kuiper\db\DateTimeFactoryInterface;
use PHPUnit\Framework\TestCase;

/**
 * 时间工厂：统一 'Y-m-d H:i:s' 的存取格式，Carbon 版本返回不可变 Carbon 实例.
 */
class DateTimeFactoryTest extends TestCase
{
    public function testCurrentTimeStringUsesExpectedFormat(): void
    {
        $factory = new DateTimeFactory();

        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $factory->currentTimeString());
    }

    public function testStringToTimeReturnsDateTimeImmutable(): void
    {
        $factory = new DateTimeFactory();

        $time = $factory->stringToTime('2024-03-15 10:20:30');

        $this->assertInstanceOf(\DateTimeImmutable::class, $time);
        $this->assertSame('2024-03-15 10:20:30', $time->format('Y-m-d H:i:s'));
    }

    public function testTimeToStringUsesExpectedFormat(): void
    {
        $factory = new DateTimeFactory();

        $this->assertSame(
            '2024-03-15 10:20:30',
            $factory->timeToString(new \DateTimeImmutable('2024-03-15 10:20:30'))
        );
    }

    public function testCarbonFactoryReturnsCarbonImmutable(): void
    {
        $factory = new CarbonDateTimeFactory();

        $this->assertInstanceOf(DateTimeFactoryInterface::class, $factory);

        $time = $factory->stringToTime('2024-03-15 10:20:30');

        $this->assertInstanceOf(CarbonImmutable::class, $time);
        $this->assertSame('2024-03-15 10:20:30', $time->format('Y-m-d H:i:s'));
    }

    public function testCarbonFactorySharesTheSameTimeFormat(): void
    {
        $factory = new CarbonDateTimeFactory();

        $this->assertSame('2024-03-15 10:20:30', $factory->timeToString(new \DateTimeImmutable('2024-03-15 10:20:30')));
        $this->assertSame(DateTimeFactory::TIME_FORMAT, 'Y-m-d H:i:s');
    }

    public function testDateToStringUsesDateOnlyFormat(): void
    {
        $factory = new DateTimeFactory();

        $this->assertSame('2024-03-15', $factory->dateToString(new \DateTimeImmutable('2024-03-15 10:20:30')));
        $this->assertSame(DateTimeFactory::DATE_FORMAT, 'Y-m-d');
    }
}
