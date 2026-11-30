<?php

declare(strict_types=1);

namespace kuiper\reflection\type;

use kuiper\reflection\ReflectionType;
use kuiper\reflection\type\MixedType;
use PHPUnit\Framework\TestCase;

class MixedTypeTest extends TestCase
{
    public function testGetName(): void
    {
        $type = new MixedType();
        $this->assertEquals('mixed', $type->getName());
    }

    public function testParseTypeString(): void
    {
        $type = ReflectionType::parse('mixed');
        $this->assertInstanceOf(MixedType::class, $type);
    }

    public function testDisplayName(): void
    {
        $type = new MixedType();
        $this->assertEquals('mixed', (string) $type);
    }

    public function testValidateAnyValue(): void
    {
        $type = new MixedType();

        $this->assertTrue($type->isValid(null));
        $this->assertTrue($type->isValid('string'));
        $this->assertTrue($type->isValid(123));
        $this->assertTrue($type->isValid(true));
        $this->assertTrue($type->isValid([]));
        $this->assertTrue($type->isValid(new \stdClass()));
    }

    public function testSanitizeReturnsSame(): void
    {
        $type = new MixedType();

        $value = new \stdClass();
        $this->assertSame($value, $type->sanitize($value));
        $this->assertSame('test', $type->sanitize('test'));
        $this->assertSame(123, $type->sanitize(123));
    }

    public function testAllowsNull(): void
    {
        $type = new MixedType();
        $this->assertTrue($type->allowsNull());
    }

    public function testEquals(): void
    {
        $type1 = new MixedType();
        $type2 = new MixedType();
        $type3 = ReflectionType::parse('string');

        $this->assertTrue($type1->equals($type2));
        $this->assertFalse($type1->equals($type3));
    }
}
