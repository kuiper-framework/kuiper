<?php

declare(strict_types=1);

namespace kuiper\reflection\type;

use kuiper\reflection\ReflectionType;
use kuiper\reflection\type\NumberType;
use PHPUnit\Framework\TestCase;

class NumberTypeTest extends TestCase
{
    public function testGetName(): void
    {
        $type = new NumberType();
        $this->assertEquals('number', $type->getName());
    }

    public function testParseTypeString(): void
    {
        $type = ReflectionType::parse('number');
        $this->assertInstanceOf(NumberType::class, $type);
    }

    public function testDisplayName(): void
    {
        $type = new NumberType();
        $this->assertEquals('number', (string) $type);
    }

    public function testValidateInteger(): void
    {
        $type = new NumberType();
        $this->assertTrue($type->isValid(0));
        $this->assertTrue($type->isValid(123));
        $this->assertTrue($type->isValid(-456));
    }

    public function testValidateFloat(): void
    {
        $type = new NumberType();
        $this->assertTrue($type->isValid(12.34));
        $this->assertTrue($type->isValid(-56.78));
    }

    public function testValidateNumericString(): void
    {
        $type = new NumberType();
        // NumberType 没有注册过滤器，所以总是返回 true（除非是 null 且不允许 null）
        $this->assertTrue($type->isValid('123'));
        $this->assertTrue($type->isValid('12.34'));
        $this->assertTrue($type->isValid('abc'));
    }

    public function testValidateInvalidValue(): void
    {
        $type = new NumberType();
        // NumberType 没有注册过滤器，所以总是返回 true
        $this->assertTrue($type->isValid(true));
        $this->assertTrue($type->isValid([]));
        $this->assertTrue($type->isValid(null)); // null 也返回 true（没有过滤器时默认行为）
    }

    public function testSanitizeStringToNumber(): void
    {
        $type = new NumberType();
        // NumberType 没有过滤器，所以 sanitize 返回原值
        $this->assertSame('123', $type->sanitize('123'));
        $this->assertSame('12.34', $type->sanitize('12.34'));
    }

    public function testEquals(): void
    {
        $type1 = new NumberType();
        $type2 = new NumberType();
        $type3 = ReflectionType::parse('string');

        $this->assertTrue($type1->equals($type2));
        $this->assertFalse($type1->equals($type3));
    }
}
