<?php

declare(strict_types=1);

namespace kuiper\reflection\filter;

use kuiper\reflection\ReflectionType;
use PHPUnit\Framework\TestCase;

class ObjectTypeFilterTest extends TestCase
{
    public function testValidateObject(): void
    {
        $type = ReflectionType::parse('object');
        $this->assertTrue($type->isValid(new \stdClass()));
        $this->assertTrue($type->isValid(new class () {
        }));
    }

    public function testValidateAnonymousObject(): void
    {
        $type = ReflectionType::parse('object');
        $obj = new class () {
            public $name = 'test';
        };
        $this->assertTrue($type->isValid($obj));
    }

    public function testValidateInvalidValue(): void
    {
        $type = ReflectionType::parse('object');
        $this->assertFalse($type->isValid('not an object'));
        $this->assertFalse($type->isValid(123));
        $this->assertFalse($type->isValid(true));
        $this->assertFalse($type->isValid([]));
    }

    public function testSanitizeReturnsSame(): void
    {
        $type = ReflectionType::parse('object');
        $obj = new \stdClass();
        $this->assertSame($obj, $type->sanitize($obj));
    }

    public function testSanitizeInvalidValueReturnsSame(): void
    {
        $type = ReflectionType::parse('object');
        // 无效值原样返回
        $this->assertSame('not an object', $type->sanitize('not an object'));
    }

    public function testValidateNullableObject(): void
    {
        $type = ReflectionType::parse('?object');
        $this->assertTrue($type->isValid(null));
        $this->assertTrue($type->isValid(new \stdClass()));
    }

    public function testSanitizeNullableObject(): void
    {
        $type = ReflectionType::parse('?object');
        $this->assertNull($type->sanitize(null));
        $obj = new \stdClass();
        $this->assertSame($obj, $type->sanitize($obj));
    }
}
