<?php

declare(strict_types=1);

namespace kuiper\reflection\filter;

use kuiper\reflection\ReflectionType;
use PHPUnit\Framework\TestCase;

class FloatTypeFilterTest extends TestCase
{
    public function testValidateFloat(): void
    {
        $type = ReflectionType::parse('float');
        $this->assertTrue($type->isValid(12.34));
        $this->assertTrue($type->isValid(-56.78));
        $this->assertTrue($type->isValid(0.0));
    }

    public function testValidateInteger(): void
    {
        $type = ReflectionType::parse('float');
        $this->assertTrue($type->isValid(123));
        $this->assertTrue($type->isValid(-456));
        $this->assertTrue($type->isValid(0));
    }

    public function testValidateFloatString(): void
    {
        $type = ReflectionType::parse('float');
        $this->assertTrue($type->isValid('12.34'));
        $this->assertTrue($type->isValid('-56.78'));
        $this->assertTrue($type->isValid('0'));
    }

    public function testValidateIntegerString(): void
    {
        $type = ReflectionType::parse('float');
        $this->assertTrue($type->isValid('123'));
        $this->assertTrue($type->isValid('-456'));
    }

    public function testValidateBoolean(): void
    {
        $type = ReflectionType::parse('float');
        $this->assertTrue($type->isValid(true)); // true 转换为 1.0
        $this->assertFalse($type->isValid(false)); // false 返回 false，不是有效浮点数
    }

    public function testValidateInvalidValues(): void
    {
        $type = ReflectionType::parse('float');
        $this->assertFalse($type->isValid('abc'));
        $this->assertFalse($type->isValid([]));
        $this->assertFalse($type->isValid(new \stdClass()));
    }

    public function testSanitizeToFloat(): void
    {
        $type = ReflectionType::parse('float');
        $this->assertSame(12.34, $type->sanitize(12.34));
        $this->assertSame(12.34, $type->sanitize('12.34'));
        $this->assertSame(-56.78, $type->sanitize('-56.78'));
    }

    public function testSanitizeIntegerToFloat(): void
    {
        $type = ReflectionType::parse('float');
        $this->assertSame(123.0, $type->sanitize(123));
        $this->assertSame(123.0, $type->sanitize('123'));
    }

    public function testSanitizeBoolean(): void
    {
        $type = ReflectionType::parse('float');
        $this->assertSame(1.0, $type->sanitize(true));
        $this->assertSame(0.0, $type->sanitize(false));
    }

    public function testSanitizeInvalidValueReturnsZero(): void
    {
        $type = ReflectionType::parse('float');
        // 无效值转换为 0.0
        $this->assertSame(0.0, $type->sanitize('abc'));
    }

    public function testValidateNullableFloat(): void
    {
        $type = ReflectionType::parse('?float');
        $this->assertTrue($type->isValid(null));
        $this->assertTrue($type->isValid(12.34));
    }

    public function testSanitizeNullableFloat(): void
    {
        $type = ReflectionType::parse('?float');
        $this->assertNull($type->sanitize(null));
        $this->assertSame(12.34, $type->sanitize('12.34'));
    }
}
