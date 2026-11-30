<?php

declare(strict_types=1);

namespace kuiper\reflection\type;

use kuiper\reflection\ReflectionType;
use kuiper\reflection\type\FloatType;
use PHPUnit\Framework\TestCase;

class FloatTypeTest extends TestCase
{
    public function testGetName(): void
    {
        $type = new FloatType();
        $this->assertEquals('float', $type->getName());
    }

    public function testIsPrimitive(): void
    {
        $type = new FloatType();
        $this->assertTrue($type->isPrimitive());
    }

    public function testIsScalar(): void
    {
        $type = new FloatType();
        $this->assertTrue($type->isScalar());
    }

    public function testIsNotArray(): void
    {
        $type = new FloatType();
        $this->assertFalse($type->isArray());
    }

    public function testIsNotComposite(): void
    {
        $type = new FloatType();
        $this->assertFalse($type->isComposite());
    }

    public function testAllowsNullByDefault(): void
    {
        $type = new FloatType();
        $this->assertFalse($type->allowsNull());
    }

    public function testWithAllowsNull(): void
    {
        $type = new FloatType();
        $nullableType = $type->withAllowsNull(true);

        $this->assertTrue($nullableType->allowsNull());
        $this->assertNotSame($type, $nullableType);
    }

    public function testParseTypeString(): void
    {
        $type = ReflectionType::parse('float');
        $this->assertInstanceOf(FloatType::class, $type);
    }

    public function testParseDoubleTypeString(): void
    {
        $type = ReflectionType::parse('double');
        $this->assertInstanceOf(FloatType::class, $type);
    }

    public function testDisplayName(): void
    {
        $type = new FloatType();
        $this->assertEquals('float', (string) $type);
    }

    public function testValidateValue(): void
    {
        $type = new FloatType();

        $this->assertTrue($type->isValid(0.0));
        $this->assertTrue($type->isValid(12.34));
        $this->assertTrue($type->isValid(-56.78));
        $this->assertTrue($type->isValid(123)); // 整数也是有效的浮点数
        // 字符串数字会被过滤器转换
        $this->assertTrue($type->isValid('12.34'));
        // true 会被过滤器转换为 1.0
        $this->assertTrue($type->isValid(true));
        // null 无法转换为浮点数（返回false）
        $this->assertFalse($type->isValid(null));
    }

    public function testSanitizeValue(): void
    {
        $type = new FloatType();

        $this->assertEquals(12.34, $type->sanitize(12.34));
        $this->assertEquals(12.0, $type->sanitize(12));
        $this->assertEquals(12.34, $type->sanitize('12.34'));
    }

    public function testEquals(): void
    {
        $type1 = new FloatType();
        $type2 = new FloatType();
        $type3 = ReflectionType::parse('int');

        $this->assertTrue($type1->equals($type2));
        $this->assertFalse($type1->equals($type3));
    }

    public function testEqualsWithNullability(): void
    {
        $type1 = new FloatType();
        $type2 = new FloatType(true);

        $this->assertFalse($type1->equals($type2));
    }
}
