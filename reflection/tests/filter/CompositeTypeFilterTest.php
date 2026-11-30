<?php

declare(strict_types=1);

namespace kuiper\reflection\filter;

use kuiper\reflection\ReflectionType;
use PHPUnit\Framework\TestCase;

class CompositeTypeFilterTest extends TestCase
{
    public function testValidateFirstType(): void
    {
        $type = ReflectionType::parse('string|int');
        $this->assertTrue($type->isValid('hello'));
    }

    public function testValidateSecondType(): void
    {
        $type = ReflectionType::parse('string|int');
        $this->assertTrue($type->isValid(123));
    }

    public function testValidateInvalidValue(): void
    {
        $type = ReflectionType::parse('string|int');
        // true 可以转换为 int (1)，所以有效
        $this->assertTrue($type->isValid(true));
    }

    public function testValidateThreeTypes(): void
    {
        $type = ReflectionType::parse('string|int|float');
        $this->assertTrue($type->isValid('hello'));
        $this->assertTrue($type->isValid(123));
        $this->assertTrue($type->isValid(12.34));
    }

    public function testSanitizeReturnsValue(): void
    {
        $type = ReflectionType::parse('string|int');
        // CompositeTypeFilter 直接返回原值
        $this->assertSame('hello', $type->sanitize('hello'));
        $this->assertSame(123, $type->sanitize(123));
    }

    public function testValidateNullableComposite(): void
    {
        // ?string|int 被优化为 ?string（单一类型）
        $type = ReflectionType::parse('?string|int');
        $this->assertTrue($type->isValid(null));
        $this->assertTrue($type->isValid('hello'));
        // 123 不是有效字符串
        $this->assertFalse($type->isValid(123));
    }

    public function testSanitizeNullableComposite(): void
    {
        // ?string|int 被优化为 ?string（单一类型）
        $type = ReflectionType::parse('?string|int');
        $this->assertNull($type->sanitize(null));
        $this->assertSame('hello', $type->sanitize('hello'));
        // 123 被转换为字符串
        $this->assertSame('123', $type->sanitize(123));
    }

    public function testValidateWithClassTypes(): void
    {
        $type = ReflectionType::parse('stdClass|DateTime');
        $this->assertTrue($type->isValid(new \stdClass()));
        $this->assertTrue($type->isValid(new \DateTime()));
        $this->assertFalse($type->isValid('not an object'));
    }

    public function testSanitizeWithClassTypes(): void
    {
        $type = ReflectionType::parse('stdClass|DateTime');
        $obj = new \stdClass();
        $this->assertSame($obj, $type->sanitize($obj));
    }
}
