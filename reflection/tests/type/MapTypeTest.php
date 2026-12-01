<?php

declare(strict_types=1);

namespace kuiper\reflection\type;

use kuiper\reflection\ReflectionType;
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

        $this->assertTrue($type->isValid(['a' => 1, 'b' => 2]));
    }

    public function testValidateInvalidKeyType(): void
    {
        $type = new MapType(
            ReflectionType::parse('string'),
            ReflectionType::parse('int')
        );

        // 原断言 assertTrue 固化了缺陷：MapType 未注册过滤器时 isValid 对
        // 任意值返回 true，键/值类型形同虚设；注册 MapTypeFilter 后应按
        // 键类型校验拒绝 int 键
        $this->assertFalse($type->isValid([1 => 'a', 2 => 'b']));
    }

    public function testValidateInvalidValueType(): void
    {
        $type = new MapType(
            ReflectionType::parse('string'),
            ReflectionType::parse('int')
        );

        // 原断言 assertTrue 固化了缺陷：同上，未注册过滤器导致值类型不校验
        $this->assertFalse($type->isValid(['a' => 'b', 'c' => 'd']));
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
