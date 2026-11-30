<?php

declare(strict_types=1);

namespace kuiper\reflection\type;

use kuiper\reflection\ReflectionType;
use kuiper\reflection\type\IntegerType;
use PHPUnit\Framework\TestCase;

class IntegerTypeTest extends TestCase
{
    public function testGetName(): void
    {
        $type = new IntegerType();
        $this->assertEquals('int', $type->getName());
    }

    public function testIsPrimitive(): void
    {
        $type = new IntegerType();
        $this->assertTrue($type->isPrimitive());
    }

    public function testIsScalar(): void
    {
        $type = new IntegerType();
        $this->assertTrue($type->isScalar());
    }

    public function testIsNotArray(): void
    {
        $type = new IntegerType();
        $this->assertFalse($type->isArray());
    }

    public function testIsNotComposite(): void
    {
        $type = new IntegerType();
        $this->assertFalse($type->isComposite());
    }

    public function testAllowsNullByDefault(): void
    {
        $type = new IntegerType();
        $this->assertFalse($type->allowsNull());
    }

    public function testWithAllowsNull(): void
    {
        $type = new IntegerType();
        $nullableType = $type->withAllowsNull(true);

        $this->assertTrue($nullableType->allowsNull());
        $this->assertNotSame($type, $nullableType);
    }

    public function testParseTypeString(): void
    {
        $type = ReflectionType::parse('int');
        $this->assertInstanceOf(IntegerType::class, $type);
    }

    public function testParseIntegerTypeString(): void
    {
        $type = ReflectionType::parse('integer');
        $this->assertInstanceOf(IntegerType::class, $type);
    }

    public function testDisplayName(): void
    {
        $type = new IntegerType();
        $this->assertEquals('int', (string) $type);
    }

    public function testValidateValue(): void
    {
        $type = new IntegerType();

        $this->assertTrue($type->isValid(0));
        $this->assertTrue($type->isValid(123));
        $this->assertTrue($type->isValid(-456));
        // 字符串数字会被过滤器转换
        $this->assertTrue($type->isValid('123'));
        // 浮点数无法转换为整数
        $this->assertFalse($type->isValid(12.34));
        // true 会被过滤器转换为 1
        $this->assertTrue($type->isValid(true));
        // null 无法转换为整数（返回false）
        $this->assertFalse($type->isValid(null));
    }

    public function testSanitizeValue(): void
    {
        $type = new IntegerType();

        $this->assertEquals(123, $type->sanitize(123));
        $this->assertEquals(123, $type->sanitize('123'));
        $this->assertEquals(1, $type->sanitize(true));
    }

    public function testEquals(): void
    {
        $type1 = new IntegerType();
        $type2 = new IntegerType();
        $type3 = ReflectionType::parse('string');

        $this->assertTrue($type1->equals($type2));
        $this->assertFalse($type1->equals($type3));
    }

    public function testEqualsWithNullability(): void
    {
        $type1 = new IntegerType();
        $type2 = new IntegerType(true);

        $this->assertFalse($type1->equals($type2));
    }
}
