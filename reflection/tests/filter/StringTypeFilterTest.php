<?php

declare(strict_types=1);

namespace kuiper\reflection\filter;

use kuiper\reflection\ReflectionType;
use PHPUnit\Framework\TestCase;

class StringTypeFilterTest extends TestCase
{
    public function testValidateString(): void
    {
        $type = ReflectionType::parse('string');
        $this->assertTrue($type->isValid('hello'));
        $this->assertTrue($type->isValid(''));
        $this->assertTrue($type->isValid('123'));
    }

    public function testValidateNumericString(): void
    {
        $type = ReflectionType::parse('string');
        $this->assertTrue($type->isValid('123'));
        $this->assertTrue($type->isValid('12.34'));
        $this->assertTrue($type->isValid('0'));
    }

    public function testValidateObjectWithToString(): void
    {
        $type = ReflectionType::parse('string');
        $obj = new class () {
            public function __toString()
            {
                return 'test';
            }
        };
        // __toString 对象不被认为是有效字符串
        $this->assertFalse($type->isValid($obj));
    }

    public function testValidateInvalidValues(): void
    {
        $type = ReflectionType::parse('string');
        $this->assertFalse($type->isValid(123));
        $this->assertFalse($type->isValid(true));
        $this->assertFalse($type->isValid([]));
        $this->assertFalse($type->isValid(new \stdClass()));
    }

    public function testSanitizeToString(): void
    {
        $type = ReflectionType::parse('string');
        $this->assertSame('hello', $type->sanitize('hello'));
        $this->assertSame('', $type->sanitize(''));
    }

    public function testSanitizeInteger(): void
    {
        $type = ReflectionType::parse('string');
        $this->assertSame('123', $type->sanitize(123));
    }

    public function testSanitizeFloat(): void
    {
        $type = ReflectionType::parse('string');
        $this->assertSame('12.34', $type->sanitize(12.34));
    }

    public function testSanitizeBoolean(): void
    {
        $type = ReflectionType::parse('string');
        $this->assertSame('1', $type->sanitize(true));
        $this->assertSame('', $type->sanitize(false));
    }

    public function testSanitizeObjectWithToString(): void
    {
        $type = ReflectionType::parse('string');
        $obj = new class () {
            public function __toString()
            {
                return 'test';
            }
        };
        $this->assertSame('test', $type->sanitize($obj));
    }

    public function testSanitizeInvalidValueReturnsString(): void
    {
        $type = ReflectionType::parse('string');
        // 测试其他类型的值也转换为字符串
        $this->assertSame('123.45', $type->sanitize(123.45));
    }

    public function testValidateNullableString(): void
    {
        $type = ReflectionType::parse('?string');
        $this->assertTrue($type->isValid(null));
        $this->assertTrue($type->isValid('hello'));
    }

    public function testSanitizeNullableString(): void
    {
        $type = ReflectionType::parse('?string');
        $this->assertNull($type->sanitize(null));
        $this->assertSame('hello', $type->sanitize('hello'));
    }
}
