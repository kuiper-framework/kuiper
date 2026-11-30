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

namespace kuiper\db\tests\converter;

use kuiper\db\converter\DateConverter;
use kuiper\db\converter\DateTimeConverter;
use kuiper\db\DateTimeFactory;
use kuiper\db\metadata\ColumnInterface;
use PHPUnit\Framework\TestCase;

/**
 * 日期/时间列：DateTimeConverter 用 'Y-m-d H:i:s'，DateConverter 用 'Y-m-d'.
 */
class DateTimeConverterTest extends TestCase
{
    public function testDateTimeIsFormattedWithSeconds(): void
    {
        $converter = new DateTimeConverter(new DateTimeFactory());

        $this->assertSame(
            '2024-03-15 10:20:30',
            $converter->convertToDatabaseColumn(new \DateTimeImmutable('2024-03-15 10:20:30'), $this->createColumn())
        );
    }

    public function testDateIsFormattedWithoutTimePart(): void
    {
        $converter = new DateConverter(new DateTimeFactory());

        $this->assertSame(
            '2024-03-15',
            $converter->convertToDatabaseColumn(new \DateTimeImmutable('2024-03-15 10:20:30'), $this->createColumn())
        );
    }

    public function testScalarValueIsPassedThrough(): void
    {
        $converter = new DateTimeConverter(new DateTimeFactory());

        $this->assertSame('2024-03-15', $converter->convertToDatabaseColumn('2024-03-15', $this->createColumn()));
    }

    public function testNonScalarValueBecomesEmptyString(): void
    {
        $converter = new DateTimeConverter(new DateTimeFactory());

        $this->assertSame('', $converter->convertToDatabaseColumn(null, $this->createColumn()));
        $this->assertSame('', $converter->convertToDatabaseColumn([1], $this->createColumn()));
    }

    public function testDatabaseValueIsParsedIntoDateTime(): void
    {
        $converter = new DateTimeConverter(new DateTimeFactory());

        $value = $converter->convertToEntityAttribute('2024-03-15 10:20:30', $this->createColumn());

        $this->assertInstanceOf(\DateTimeImmutable::class, $value);
        $this->assertSame('2024-03-15 10:20:30', $value->format('Y-m-d H:i:s'));
    }

    public function testNonStringDatabaseValueBecomesNull(): void
    {
        $converter = new DateTimeConverter(new DateTimeFactory());

        $this->assertNull($converter->convertToEntityAttribute(null, $this->createColumn()));
        $this->assertNull($converter->convertToEntityAttribute(20240315, $this->createColumn()));
    }

    public function testUnparsableDatabaseValueBecomesNull(): void
    {
        $converter = new DateTimeConverter(new DateTimeFactory());

        $this->assertNull($converter->convertToEntityAttribute('not-a-date', $this->createColumn()));
    }

    private function createColumn(): ColumnInterface
    {
        return $this->createStub(ColumnInterface::class);
    }
}
