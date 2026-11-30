<?php

declare(strict_types=1);

namespace kuiper\reflection\type;

use kuiper\reflection\ReflectionType;
use kuiper\reflection\type\NullType;
use PHPUnit\Framework\TestCase;

class NullTypeTest extends TestCase
{
    public function testGetName(): void
    {
        $type = new NullType();
        $this->assertEquals('null', $type->getName());
    }

    public function testParseTypeString(): void
    {
        $type = ReflectionType::parse('null');
        $this->assertInstanceOf(NullType::class, $type);
    }

    public function testDisplayName(): void
    {
        $type = new NullType();
        $this->assertEquals('null', (string) $type);
    }

    public function testValidateNull(): void
    {
        $type = new NullType();
        $this->assertTrue($type->isValid(null));
    }

    public function testValidateNonNullThrowsException(): void
    {
        $type = new NullType();
        $this->assertFalse($type->isValid('anything'));
        $this->assertFalse($type->isValid(123));
        $this->assertFalse($type->isValid(true));
        $this->assertFalse($type->isValid([]));
    }

    public function testSanitizeAlwaysReturnsNull(): void
    {
        $type = new NullType();
        $this->assertNull($type->sanitize(null));
        $this->assertNull($type->sanitize('anything'));
        $this->assertNull($type->sanitize(123));
    }

    public function testAllowsNull(): void
    {
        $type = new NullType();
        // NullType 表示 null 值，但 allowsNull() 返回 false
        // 因为它不是一个"可空"的类型包装器
        $this->assertFalse($type->allowsNull());
    }

    public function testEquals(): void
    {
        $type1 = new NullType();
        $type2 = new NullType();
        $type3 = ReflectionType::parse('string');

        $this->assertTrue($type1->equals($type2));
        $this->assertFalse($type1->equals($type3));
    }
}
