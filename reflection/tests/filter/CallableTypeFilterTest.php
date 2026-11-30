<?php

declare(strict_types=1);

namespace kuiper\reflection\filter;

use kuiper\reflection\ReflectionType;
use PHPUnit\Framework\TestCase;

class CallableTypeFilterTest extends TestCase
{
    public function testValidateClosure(): void
    {
        $type = ReflectionType::parse('callable');
        $closure = function () {
            return 'hello';
        };
        $this->assertTrue($type->isValid($closure));
    }

    public function testValidateFunctionName(): void
    {
        $type = ReflectionType::parse('callable');
        $this->assertTrue($type->isValid('strlen'));
    }

    public function testValidateObjectWithInvoke(): void
    {
        $type = ReflectionType::parse('callable');
        $obj = new class () {
            public function __invoke(): string
            {
                return 'hello';
            }
        };
        $this->assertTrue($type->isValid($obj));
    }

    public function testValidateInvalidValue(): void
    {
        $type = ReflectionType::parse('callable');
        $this->assertFalse($type->isValid('not a function'));
        $this->assertFalse($type->isValid(123));
        $this->assertFalse($type->isValid([]));
        $this->assertFalse($type->isValid(new \stdClass()));
    }

    public function testSanitizeReturnsSame(): void
    {
        $type = ReflectionType::parse('callable');
        $closure = function () {
            return 'hello';
        };
        $this->assertSame($closure, $type->sanitize($closure));
    }

    public function testSanitizeInvalidValueReturnsSame(): void
    {
        $type = ReflectionType::parse('callable');
        // 无效值原样返回
        $this->assertSame('not a function', $type->sanitize('not a function'));
    }

    public function testValidateNullableCallable(): void
    {
        $type = ReflectionType::parse('?callable');
        $this->assertTrue($type->isValid(null));
        $closure = function () {
            return 'hello';
        };
        $this->assertTrue($type->isValid($closure));
    }

    public function testSanitizeNullableCallable(): void
    {
        $type = ReflectionType::parse('?callable');
        $this->assertNull($type->sanitize(null));
        $closure = function () {
            return 'hello';
        };
        $this->assertSame($closure, $type->sanitize($closure));
    }
}
