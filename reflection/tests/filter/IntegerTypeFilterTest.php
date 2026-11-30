<?php

declare(strict_types=1);

namespace kuiper\reflection\filter;

use kuiper\reflection\ReflectionType;
use PHPUnit\Framework\TestCase;

class IntegerTypeFilterTest extends TestCase
{
    public function testValidateInteger(): void
    {
        $type = ReflectionType::parse('int');
        $this->assertTrue($type->isValid(0));
        $this->assertTrue($type->isValid(123));
        $this->assertTrue($type->isValid(-456));
    }

    public function testValidateIntegerString(): void
    {
        $type = ReflectionType::parse('int');
        $this->assertTrue($type->isValid('123'));
        $this->assertTrue($type->isValid('-456'));
        $this->assertTrue($type->isValid('0'));
    }

    public function testValidateFloatString(): void
    {
        $type = ReflectionType::parse('int');
        $this->assertFalse($type->isValid('12.34'));
    }

    public function testValidateFloat(): void
    {
        $type = ReflectionType::parse('int');
        $this->assertFalse($type->isValid(12.34));
    }

    public function testValidateBoolean(): void
    {
        $type = ReflectionType::parse('int');
        $this->assertTrue($type->isValid(true)); // true 转换为 1
        $this->assertFalse($type->isValid(false)); // false 返回 false，不是有效整数
    }

    public function testValidateInvalidValues(): void
    {
        $type = ReflectionType::parse('int');
        $this->assertFalse($type->isValid('abc'));
        $this->assertFalse($type->isValid([]));
        $this->assertFalse($type->isValid(new \stdClass()));
    }

    public function testSanitizeToInteger(): void
    {
        $type = ReflectionType::parse('int');
        $this->assertSame(123, $type->sanitize(123));
        $this->assertSame(123, $type->sanitize('123'));
        $this->assertSame(-456, $type->sanitize('-456'));
    }

    public function testSanitizeFloatToInteger(): void
    {
        $type = ReflectionType::parse('int');
        $this->assertSame(12, $type->sanitize(12.34));
        $this->assertSame(12, $type->sanitize('12.34'));
    }

    public function testSanitizeBoolean(): void
    {
        $type = ReflectionType::parse('int');
        $this->assertSame(1, $type->sanitize(true));
        $this->assertSame(0, $type->sanitize(false));
    }

    public function testSanitizeInvalidValueReturnsZero(): void
    {
        $type = ReflectionType::parse('int');
        // 无效值转换为 0
        $this->assertSame(0, $type->sanitize('abc'));
    }

    public function testValidateNullableInteger(): void
    {
        $type = ReflectionType::parse('?int');
        $this->assertTrue($type->isValid(null));
        $this->assertTrue($type->isValid(123));
    }

    public function testSanitizeNullableInteger(): void
    {
        $type = ReflectionType::parse('?int');
        $this->assertNull($type->sanitize(null));
        $this->assertSame(123, $type->sanitize('123'));
    }
}
