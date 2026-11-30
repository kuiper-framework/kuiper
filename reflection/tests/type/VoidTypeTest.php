<?php

declare(strict_types=1);

namespace kuiper\reflection\type;

use kuiper\reflection\ReflectionType;
use kuiper\reflection\type\VoidType;
use PHPUnit\Framework\TestCase;

class VoidTypeTest extends TestCase
{
    public function testGetName(): void
    {
        $type = new VoidType();
        $this->assertEquals('void', $type->getName());
    }

    public function testParseTypeString(): void
    {
        $type = ReflectionType::parse('void');
        $this->assertInstanceOf(VoidType::class, $type);
    }

    public function testDisplayName(): void
    {
        $type = new VoidType();
        $this->assertEquals('void', (string) $type);
    }

    public function testAllowsNull(): void
    {
        $type = new VoidType();
        // VoidType 表示 void 类型，但 allowsNull() 返回 false
        $this->assertFalse($type->allowsNull());
    }

    public function testEquals(): void
    {
        $type1 = new VoidType();
        $type2 = new VoidType();
        $type3 = ReflectionType::parse('null');

        $this->assertTrue($type1->equals($type2));
        $this->assertFalse($type1->equals($type3));
    }
}
