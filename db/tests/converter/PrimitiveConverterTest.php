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

use kuiper\db\converter\PrimitiveConverter;
use kuiper\db\metadata\ColumnInterface;
use kuiper\reflection\ReflectionType;
use PHPUnit\Framework\TestCase;

/**
 * 基础类型列：写入时保持标量，读出时按列类型做强制转换.
 */
class PrimitiveConverterTest extends TestCase
{
    public function testScalarValueIsPassedThrough(): void
    {
        $converter = new PrimitiveConverter(ReflectionType::parse('int'));

        $this->assertSame(5, $converter->convertToDatabaseColumn(5, $this->createColumn()));
    }

    public function testNullValueIsPassedThrough(): void
    {
        $converter = new PrimitiveConverter(ReflectionType::parse('string'));

        $this->assertNull($converter->convertToDatabaseColumn(null, $this->createColumn()));
    }

    public function testNonScalarValueIsRejected(): void
    {
        $converter = new PrimitiveConverter(ReflectionType::parse('int'));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot convert array to int');

        $converter->convertToDatabaseColumn([1, 2], $this->createColumn());
    }

    public function testInvalidScalarForTypedColumnIsRejected(): void
    {
        // 原实现只挡非标量：int 列收到 'abc' 原样写库，与读路径的 sanitize 强转不对称
        $converter = new PrimitiveConverter(ReflectionType::parse('int'));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot convert');

        $converter->convertToDatabaseColumn('abc', $this->createColumn());
    }

    public function testNonScalarObjectIsRejected(): void
    {
        $converter = new PrimitiveConverter(ReflectionType::parse('string'));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot convert stdClass to string');

        $converter->convertToDatabaseColumn(new \stdClass(), $this->createColumn());
    }

    public function testDatabaseValueIsSanitizedToInt(): void
    {
        $converter = new PrimitiveConverter(ReflectionType::parse('int'));

        $this->assertSame(12, $converter->convertToEntityAttribute('12', $this->createColumn()));
    }

    public function testDatabaseValueIsSanitizedToString(): void
    {
        $converter = new PrimitiveConverter(ReflectionType::parse('string'));

        $this->assertSame('12', $converter->convertToEntityAttribute(12, $this->createColumn()));
    }

    public function testDatabaseValueIsSanitizedToFloat(): void
    {
        $converter = new PrimitiveConverter(ReflectionType::parse('float'));

        $this->assertSame(1.5, $converter->convertToEntityAttribute('1.5', $this->createColumn()));
    }

    /**
     * 类名键注册的实例不绑定类型：转换时按列类型解析，行为与类型名键一致.
     */
    public function testColumnTypeDrivenInstanceResolvesTypeFromColumn(): void
    {
        $converter = new PrimitiveConverter();

        $this->assertSame(12, $converter->convertToEntityAttribute('12', $this->createTypedColumn('int')));
        $this->assertSame('12', $converter->convertToEntityAttribute(12, $this->createTypedColumn('string')));
    }

    public function testColumnTypeDrivenInstanceRejectsInvalidValue(): void
    {
        $converter = new PrimitiveConverter();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot convert array to int');

        $converter->convertToDatabaseColumn([1, 2], $this->createTypedColumn('int'));
    }

    private function createColumn(): ColumnInterface
    {
        return $this->createStub(ColumnInterface::class);
    }

    private function createTypedColumn(string $type): ColumnInterface
    {
        $column = $this->createStub(ColumnInterface::class);
        $column->method('getType')->willReturn(ReflectionType::parse($type));

        return $column;
    }
}
