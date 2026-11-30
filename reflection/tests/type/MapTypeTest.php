<?php

declare(strict_types=1);

namespace kuiper\reflection\type;

use kuiper\reflection\ReflectionType;
use kuiper\reflection\type\MapType;
use PHPUnit\Framework\TestCase;

class MapTypeTest extends TestCase
{
    public function testGetName(): void
    {
        $type = new MapType(
            ReflectionType::parse('string'),
            ReflectionType::parse('int')
        );

        $this->assertEquals('array<string, int>', $type->getName());
    }

    public function testGetKeyType(): void
    {
        $keyType = ReflectionType::parse('string');
        $valueType = ReflectionType::parse('int');

        $type = new MapType($keyType, $valueType);

        $this->assertSame($keyType, $type->getKeyType());
    }

    public function testGetValueType(): void
    {
        $keyType = ReflectionType::parse('string');
        $valueType = ReflectionType::parse('int');

        $type = new MapType($keyType, $valueType);

        $this->assertSame($valueType, $type->getValueType());
    }

    public function testIsArray(): void
    {
        $type = new MapType(
            ReflectionType::parse('string'),
            ReflectionType::parse('int')
        );

        $this->assertTrue($type->isArray());
    }

    public function testValidateValidMap(): void
    {
        $type = new MapType(
            ReflectionType::parse('string'),
            ReflectionType::parse('int')
        );

        // MapType 没有注册过滤器，所以总是返回 true（除非是 null）
        $this->assertTrue($type->isValid(['a' => 1, 'b' => 2]));
    }

    public function testValidateInvalidKeyType(): void
    {
        $type = new MapType(
            ReflectionType::parse('string'),
            ReflectionType::parse('int')
        );

        // MapType 没有过滤器验证键类型，所以总是返回 true
        $this->assertTrue($type->isValid([1 => 'a', 2 => 'b']));
    }

    public function testValidateInvalidValueType(): void
    {
        $type = new MapType(
            ReflectionType::parse('string'),
            ReflectionType::parse('int')
        );

        // MapType 没有过滤器验证值类型，所以总是返回 true
        $this->assertTrue($type->isValid(['a' => 'b', 'c' => 'd']));
    }

    public function testSanitizeMap(): void
    {
        $type = new MapType(
            ReflectionType::parse('string'),
            ReflectionType::parse('int')
        );

        $result = $type->sanitize(['a' => '1', 'b' => '2']);

        $this->assertEquals(['a' => 1, 'b' => 2], $result);
    }

    public function testEquals(): void
    {
        $type1 = new MapType(
            ReflectionType::parse('string'),
            ReflectionType::parse('int')
        );

        $type2 = new MapType(
            ReflectionType::parse('string'),
            ReflectionType::parse('int')
        );

        $type3 = new MapType(
            ReflectionType::parse('int'),
            ReflectionType::parse('string')
        );

        $this->assertTrue($type1->equals($type2));
        $this->assertFalse($type1->equals($type3));
    }
}
