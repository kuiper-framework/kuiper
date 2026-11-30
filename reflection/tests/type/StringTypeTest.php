<?php

declare(strict_types=1);

namespace kuiper\reflection\type;

use kuiper\reflection\ReflectionType;
use kuiper\reflection\type\StringType;
use PHPUnit\Framework\TestCase;

class StringTypeTest extends TestCase
{
    public function testGetName(): void
    {
        $type = new StringType();
        $this->assertEquals('string', $type->getName());
    }

    public function testIsPrimitive(): void
    {
        $type = new StringType();
        $this->assertTrue($type->isPrimitive());
    }

    public function testIsScalar(): void
    {
        $type = new StringType();
        $this->assertTrue($type->isScalar());
    }

    public function testIsNotArray(): void
    {
        $type = new StringType();
        $this->assertFalse($type->isArray());
    }

    public function testIsNotComposite(): void
    {
        $type = new StringType();
        $this->assertFalse($type->isComposite());
    }

    public function testAllowsNullByDefault(): void
    {
        $type = new StringType();
        $this->assertFalse($type->allowsNull());
    }

    public function testWithAllowsNull(): void
    {
        $type = new StringType();
        $nullableType = $type->withAllowsNull(true);

        $this->assertTrue($nullableType->allowsNull());
        $this->assertNotSame($type, $nullableType);
    }

    public function testParseTypeString(): void
    {
        $type = ReflectionType::parse('string');
        $this->assertInstanceOf(StringType::class, $type);
    }

    public function testDisplayName(): void
    {
        $type = new StringType();
        $this->assertEquals('string', (string) $type);
    }

    public function testValidateValue(): void
    {
        $type = new StringType();

        $this->assertTrue($type->isValid('hello'));
        $this->assertTrue($type->isValid(''));
        $this->assertFalse($type->isValid(123));
        $this->assertFalse($type->isValid(true));
        $this->assertFalse($type->isValid(null));
    }

    public function testSanitizeValue(): void
    {
        $type = new StringType();

        $this->assertEquals('hello', $type->sanitize('hello'));
        $this->assertEquals('123', $type->sanitize(123));
        $this->assertEquals('1', $type->sanitize(true));
    }

    public function testEquals(): void
    {
        $type1 = new StringType();
        $type2 = new StringType();
        $type3 = ReflectionType::parse('int');

        $this->assertTrue($type1->equals($type2));
        $this->assertFalse($type1->equals($type3));
    }

    public function testEqualsWithNullability(): void
    {
        $type1 = new StringType();
        $type2 = new StringType(true);

        $this->assertFalse($type1->equals($type2));
    }
}
