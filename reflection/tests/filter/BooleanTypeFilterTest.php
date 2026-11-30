<?php

declare(strict_types=1);

namespace kuiper\reflection\filter;

use kuiper\reflection\ReflectionType;
use PHPUnit\Framework\TestCase;

class BooleanTypeFilterTest extends TestCase
{
    public function testValidateBooleanTrue(): void
    {
        $type = ReflectionType::parse('bool');
        $this->assertTrue($type->isValid(true));
    }

    public function testValidateBooleanFalse(): void
    {
        $type = ReflectionType::parse('bool');
        $this->assertTrue($type->isValid(false));
    }

    public function testValidateStringTrue(): void
    {
        $type = ReflectionType::parse('bool');
        $this->assertTrue($type->isValid('true'));
        $this->assertTrue($type->isValid('1'));
        $this->assertTrue($type->isValid('yes'));
        $this->assertTrue($type->isValid('on'));
    }

    public function testValidateStringFalse(): void
    {
        $type = ReflectionType::parse('bool');
        $this->assertTrue($type->isValid('false'));
        $this->assertTrue($type->isValid('0'));
        $this->assertTrue($type->isValid('no'));
        $this->assertTrue($type->isValid('off'));
    }

    public function testValidateInteger(): void
    {
        $type = ReflectionType::parse('bool');
        $this->assertTrue($type->isValid(1));
        $this->assertTrue($type->isValid(0));
    }

    public function testValidateInvalidValues(): void
    {
        $type = ReflectionType::parse('bool');
        $this->assertFalse($type->isValid('invalid'));
        $this->assertFalse($type->isValid(2));
        $this->assertFalse($type->isValid([]));
        $this->assertFalse($type->isValid(new \stdClass()));
    }

    public function testSanitizeToBoolean(): void
    {
        $type = ReflectionType::parse('bool');
        $this->assertTrue($type->sanitize('true'));
        $this->assertTrue($type->sanitize('1'));
        $this->assertTrue($type->sanitize(1));
        $this->assertFalse($type->sanitize('false'));
        $this->assertFalse($type->sanitize('0'));
        $this->assertFalse($type->sanitize(0));
    }

    public function testSanitizePreservesBoolean(): void
    {
        $type = ReflectionType::parse('bool');
        $this->assertTrue($type->sanitize(true));
        $this->assertFalse($type->sanitize(false));
    }

    public function testSanitizeInvalidValueReturnsFalse(): void
    {
        $type = ReflectionType::parse('bool');
        // 无效值转换为 false
        $this->assertFalse($type->sanitize('invalid'));
    }

    public function testValidateNullableBoolean(): void
    {
        $type = ReflectionType::parse('?bool');
        $this->assertTrue($type->isValid(null));
        $this->assertTrue($type->isValid(true));
        $this->assertTrue($type->isValid(false));
    }

    public function testSanitizeNullableBoolean(): void
    {
        $type = ReflectionType::parse('?bool');
        $this->assertNull($type->sanitize(null));
        $this->assertTrue($type->sanitize('true'));
    }
}
