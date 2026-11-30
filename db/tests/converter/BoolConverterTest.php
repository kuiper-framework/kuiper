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

use kuiper\db\converter\BoolConverter;
use kuiper\db\metadata\ColumnInterface;
use PHPUnit\Framework\TestCase;

/**
 * bool 列在数据库里以 int 存放，读回时转换为 bool.
 */
class BoolConverterTest extends TestCase
{
    private BoolConverter $converter;

    protected function setUp(): void
    {
        $this->converter = new BoolConverter();
    }

    public function testTrueBecomesOne(): void
    {
        $this->assertSame(1, $this->converter->convertToDatabaseColumn(true, $this->createColumn()));
    }

    public function testFalseBecomesZero(): void
    {
        $this->assertSame(0, $this->converter->convertToDatabaseColumn(false, $this->createColumn()));
    }

    public function testNullBecomesZero(): void
    {
        $this->assertSame(0, $this->converter->convertToDatabaseColumn(null, $this->createColumn()));
    }

    public function testNonZeroValueBecomesOne(): void
    {
        $this->assertSame(1, $this->converter->convertToDatabaseColumn('yes', $this->createColumn()));
        $this->assertSame(1, $this->converter->convertToDatabaseColumn(5, $this->createColumn()));
    }

    public function testIntegerDatabaseValueBecomesBool(): void
    {
        $this->assertTrue($this->converter->convertToEntityAttribute(1, $this->createColumn()));
        $this->assertFalse($this->converter->convertToEntityAttribute(0, $this->createColumn()));
    }

    public function testNullDatabaseValueBecomesFalse(): void
    {
        $this->assertFalse($this->converter->convertToEntityAttribute(null, $this->createColumn()));
    }

    public function testStringDatabaseValueUsesPhpTruthiness(): void
    {
        $this->assertFalse($this->converter->convertToEntityAttribute('0', $this->createColumn()));
        $this->assertFalse($this->converter->convertToEntityAttribute('', $this->createColumn()));
        $this->assertTrue($this->converter->convertToEntityAttribute('abc', $this->createColumn()));
    }

    private function createColumn(): ColumnInterface
    {
        return $this->createStub(ColumnInterface::class);
    }
}
