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

    public function testNonScalarValueIsRejected(): void
    {
        // 原断言固化了「数组等非标量值静默压成空串」：属性类型错误被无声
        // 写成空串入库；null 列空值仍保持空串
        $converter = new DateTimeConverter(new DateTimeFactory());

        $this->assertSame('', $converter->convertToDatabaseColumn(null, $this->createColumn()));

        $this->expectException(\InvalidArgumentException::class);
        $converter->convertToDatabaseColumn([1], $this->createColumn());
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

    public function testUnparsableDatabaseValueIsRejected(): void
    {
        // 原断言固化了「无法解析的 DB 时间戳静默返回 null」：null 经
        // Column::setValue() 写入实体后下次保存整列被覆盖为 NULL，且解析
        // 失败与「列本来就是 NULL」不可区分
        $converter = new DateTimeConverter(new DateTimeFactory());

        $this->expectException(\kuiper\db\exception\MetaModelException::class);
        $this->expectExceptionMessage('not-a-date');

        $converter->convertToEntityAttribute('not-a-date', $this->createColumn());
    }

    private function createColumn(): ColumnInterface
    {
        return $this->createStub(ColumnInterface::class);
    }
}
