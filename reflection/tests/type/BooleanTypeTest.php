<?php

declare(strict_types=1);

namespace kuiper\reflection\type;

use kuiper\reflection\ReflectionType;
use kuiper\reflection\type\BooleanType;
use PHPUnit\Framework\TestCase;

class BooleanTypeTest extends TestCase
{
    public function testGetName(): void
    {
        $type = new BooleanType();
        $this->assertEquals('bool', $type->getName());
    }

    public function testIsPrimitive(): void
    {
        $type = new BooleanType();
        $this->assertTrue($type->isPrimitive());
    }

    public function testIsScalar(): void
    {
        $type = new BooleanType();
        $this->assertTrue($type->isScalar());
    }

    public function testIsNotArray(): void
    {
        $type = new BooleanType();
        $this->assertFalse($type->isArray());
    }

    public function testIsNotComposite(): void
    {
        $type = new BooleanType();
        $this->assertFalse($type->isComposite());
    }

    public function testAllowsNullByDefault(): void
    {
        $type = new BooleanType();
        $this->assertFalse($type->allowsNull());
    }

    public function testWithAllowsNull(): void
    {
        $type = new BooleanType();
        $nullableType = $type->withAllowsNull(true);

        $this->assertTrue($nullableType->allowsNull());
        $this->assertNotSame($type, $nullableType);
    }

    public function testWithAllowsNullReturnsSameWhenFalse(): void
    {
        $type = new BooleanType();
        $sameType = $type->withAllowsNull(false);

        $this->assertSame($type, $sameType);
    }

    public function testParseTypeString(): void
    {
        $type = ReflectionType::parse('bool');
        $this->assertInstanceOf(BooleanType::class, $type);
    }

    public function testParseBooleanTypeString(): void
    {
        $type = ReflectionType::parse('boolean');
        $this->assertInstanceOf(BooleanType::class, $type);
    }

    public function testDisplayName(): void
    {
        $type = new BooleanType();
        $this->assertEquals('bool', (string) $type);
    }

    public function testValidateValue(): void
    {
        $type = new BooleanType();

        // BooleanType 使用 BooleanTypeFilter 进行验证
        // filter_var 的 FILTER_VALIDATE_BOOLEAN 将 null 转换为 false
        $this->assertTrue($type->isValid(true));
        $this->assertTrue($type->isValid(false));
        $this->assertTrue($type->isValid('true'));
        $this->assertTrue($type->isValid('false'));
        $this->assertTrue($type->isValid(1));
        $this->assertTrue($type->isValid(0));
        // 注意：null 被 filter_var 转换为 false，所以被认为是有效的
        $this->assertTrue($type->isValid(null));
    }

    public function testSanitizeValue(): void
    {
        $type = new BooleanType();

        $this->assertTrue($type->sanitize(true));
        $this->assertFalse($type->sanitize(false));
    }

    public function testEquals(): void
    {
        $type1 = new BooleanType();
        $type2 = new BooleanType();
        $type3 = ReflectionType::parse('string');

        $this->assertTrue($type1->equals($type2));
        $this->assertFalse($type1->equals($type3));
    }

    public function testEqualsWithNullability(): void
    {
        $type1 = new BooleanType();
        $type2 = new BooleanType(true);

        $this->assertFalse($type1->equals($type2));
    }
}
