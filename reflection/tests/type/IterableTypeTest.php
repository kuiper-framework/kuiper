<?php

declare(strict_types=1);

namespace kuiper\reflection\type;

use kuiper\reflection\ReflectionType;
use kuiper\reflection\type\IterableType;
use PHPUnit\Framework\TestCase;

class IterableTypeTest extends TestCase
{
    public function testGetName(): void
    {
        $type = new IterableType();
        $this->assertEquals('iterable', $type->getName());
    }

    public function testParseTypeString(): void
    {
        $type = ReflectionType::parse('iterable');
        $this->assertInstanceOf(IterableType::class, $type);
    }

    public function testDisplayName(): void
    {
        $type = new IterableType();
        $this->assertEquals('iterable', (string) $type);
    }

    public function testValidateArray(): void
    {
        $type = new IterableType();
        $this->assertTrue($type->isValid([]));
        $this->assertTrue($type->isValid([1, 2, 3]));
    }

    public function testValidateIterator(): void
    {
        $type = new IterableType();
        $iterator = new \ArrayIterator([1, 2, 3]);
        $this->assertTrue($type->isValid($iterator));
    }

    public function testValidateTraversable(): void
    {
        $type = new IterableType();
        $traversable = new \stdClass();
        $this->assertFalse($type->isValid($traversable));
    }

    public function testValidateInvalidValue(): void
    {
        $type = new IterableType();
        $this->assertFalse($type->isValid('string'));
        $this->assertFalse($type->isValid(123));
        $this->assertFalse($type->isValid(true));
        $this->assertFalse($type->isValid(null));
    }

    public function testEquals(): void
    {
        $type1 = new IterableType();
        $type2 = new IterableType();
        $type3 = ReflectionType::parse('array');

        $this->assertTrue($type1->equals($type2));
        $this->assertFalse($type1->equals($type3));
    }
}
