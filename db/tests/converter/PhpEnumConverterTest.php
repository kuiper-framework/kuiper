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

use kuiper\db\converter\PhpEnumConverter;
use kuiper\db\metadata\ColumnInterface;
use kuiper\reflection\ReflectionType;
use PHPUnit\Framework\TestCase;

enum PhpEnumConverterStatus: string
{
    case Active = 'active';

    case Inactive = 'inactive';
}

enum PhpEnumConverterLevel: int
{
    case Low = 1;

    case High = 2;
}

enum PhpEnumConverterPure
{
    case First;

    case Second;
}

/**
 * PHP 枚举列：备份枚举按 value 存取，纯枚举按 name 存取.
 */
class PhpEnumConverterTest extends TestCase
{
    private PhpEnumConverter $converter;

    protected function setUp(): void
    {
        $this->converter = new PhpEnumConverter();
    }

    public function testBackedEnumInstanceIsConvertedToItsValue(): void
    {
        $this->assertSame('active', $this->converter->convertToDatabaseColumn(
            PhpEnumConverterStatus::Active,
            $this->createColumn(PhpEnumConverterStatus::class)
        ));
    }

    public function testUnitEnumInstanceIsConvertedToItsName(): void
    {
        $this->assertSame('First', $this->converter->convertToDatabaseColumn(
            PhpEnumConverterPure::First,
            $this->createColumn(PhpEnumConverterPure::class)
        ));
    }

    public function testScalarMatchingBackedEnumIsAccepted(): void
    {
        $this->assertSame('active', $this->converter->convertToDatabaseColumn(
            'active',
            $this->createColumn(PhpEnumConverterStatus::class)
        ));
    }

    public function testScalarMatchingUnitEnumNameIsAccepted(): void
    {
        $this->assertSame('First', $this->converter->convertToDatabaseColumn(
            'First',
            $this->createColumn(PhpEnumConverterPure::class)
        ));
    }

    public function testUnknownBackedEnumValueIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('does not has value nope');

        $this->converter->convertToDatabaseColumn('nope', $this->createColumn(PhpEnumConverterStatus::class));
    }

    public function testUnknownUnitEnumNameIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('does not has name nope');

        $this->converter->convertToDatabaseColumn('nope', $this->createColumn(PhpEnumConverterPure::class));
    }

    public function testNonEnumColumnTypeIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('attribute is not enum type');

        $this->converter->convertToDatabaseColumn('x', $this->createColumn('int'));
    }

    public function testBackedEnumIsRestoredFromDatabaseValue(): void
    {
        $this->assertSame(
            PhpEnumConverterStatus::Active,
            $this->converter->convertToEntityAttribute('active', $this->createColumn(PhpEnumConverterStatus::class))
        );
    }

    public function testIntBackedEnumIsRestoredFromDatabaseValue(): void
    {
        $this->assertSame(
            PhpEnumConverterLevel::Low,
            $this->converter->convertToEntityAttribute(1, $this->createColumn(PhpEnumConverterLevel::class))
        );
    }

    public function testIntBackedEnumIsRestoredFromStringDatabaseValue(): void
    {
        // PDO MySQL emulated prepares 下 int 列读到的是字符串 '1'，
        // EnumHelper::tryFrom 要求值与 backing type 严格同类型，需要归一化
        $this->assertSame(
            PhpEnumConverterLevel::High,
            $this->converter->convertToEntityAttribute('2', $this->createColumn(PhpEnumConverterLevel::class))
        );
    }

    public function testUnitEnumIsRestoredFromDatabaseValue(): void
    {
        $this->assertSame(
            PhpEnumConverterPure::First,
            $this->converter->convertToEntityAttribute('First', $this->createColumn(PhpEnumConverterPure::class))
        );
    }

    public function testNullDatabaseValueBecomesNull(): void
    {
        $this->assertNull($this->converter->convertToEntityAttribute(null, $this->createColumn(PhpEnumConverterStatus::class)));
    }

    public function testEmptyStringDatabaseValueBecomesNull(): void
    {
        $this->assertNull($this->converter->convertToEntityAttribute('', $this->createColumn(PhpEnumConverterStatus::class)));
    }

    public function testUnknownDatabaseValueIsRejected(): void
    {
        // 原断言固化了「读路径未知值静默返回 null」：列值经 setValue() 写入实体后
        // 下次保存整列会被覆盖为 NULL，且与写路径抛 InvalidArgumentException 不对称
        $this->expectException(\InvalidArgumentException::class);

        $this->converter->convertToEntityAttribute('nope', $this->createColumn(PhpEnumConverterStatus::class));
    }

    public function testUnknownUnitEnumDatabaseNameIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->converter->convertToEntityAttribute('Unknown', $this->createColumn(PhpEnumConverterPure::class));
    }

    public function testNonEnumColumnTypeIsRejectedOnRead(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('attribute is not enum type');

        $this->converter->convertToEntityAttribute('x', $this->createColumn('int'));
    }

    private function createColumn(string $type): ColumnInterface
    {
        $column = $this->createStub(ColumnInterface::class);
        $column->method('getType')->willReturn(ReflectionType::parse($type));

        return $column;
    }
}
