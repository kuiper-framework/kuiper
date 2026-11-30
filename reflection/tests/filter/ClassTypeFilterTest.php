<?php

declare(strict_types=1);

namespace kuiper\reflection\filter;

use kuiper\reflection\ReflectionType;
use PHPUnit\Framework\TestCase;

class ClassTypeFilterTest extends TestCase
{
    public function testValidateObjectOfCorrectClass(): void
    {
        $type = ReflectionType::parse('stdClass');
        $this->assertTrue($type->isValid(new \stdClass()));
    }

    public function testValidateObjectOfSubclass(): void
    {
        $type = ReflectionType::parse('stdClass');
        $obj = new class extends \stdClass {
        };
        $this->assertTrue($type->isValid($obj));
    }

    public function testValidateInvalidClass(): void
    {
        $type = ReflectionType::parse('stdClass');
        $this->assertFalse($type->isValid(new \DateTime()));
    }

    public function testValidateInvalidValue(): void
    {
        $type = ReflectionType::parse('stdClass');
        $this->assertFalse($type->isValid('DateTime'));
        $this->assertFalse($type->isValid(123));
        $this->assertFalse($type->isValid([]));
    }

    public function testValidateNullWhenAllowed(): void
    {
        $type = ReflectionType::parse('?stdClass');
        $this->assertTrue($type->isValid(null));
    }

    public function testValidateNullWhenNotAllowed(): void
    {
        $type = ReflectionType::parse('stdClass');
        $this->assertFalse($type->isValid(null));
    }

    public function testSanitizeReturnsSame(): void
    {
        $type = ReflectionType::parse('stdClass');
        $obj = new \stdClass();
        $this->assertSame($obj, $type->sanitize($obj));
    }

    public function testSanitizeInvalidValueReturnsSame(): void
    {
        $type = ReflectionType::parse('stdClass');
        // 无效值原样返回
        $this->assertSame('not an object', $type->sanitize('not an object'));
    }

    public function testSanitizeNullableClass(): void
    {
        $type = ReflectionType::parse('?stdClass');
        $this->assertNull($type->sanitize(null));
        $obj = new \stdClass();
        $this->assertSame($obj, $type->sanitize($obj));
    }

    public function testValidateInterface(): void
    {
        $type = ReflectionType::parse(\Iterator::class);
        $iterator = new \ArrayIterator([1, 2, 3]);
        $this->assertTrue($type->isValid($iterator));
    }

    public function testValidateInterfaceInvalid(): void
    {
        $type = ReflectionType::parse(\Iterator::class);
        $this->assertFalse($type->isValid(new \stdClass()));
    }
}
