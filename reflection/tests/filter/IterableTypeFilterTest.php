<?php

declare(strict_types=1);

namespace kuiper\reflection\filter;

use kuiper\reflection\ReflectionType;
use PHPUnit\Framework\TestCase;

class IterableTypeFilterTest extends TestCase
{
    public function testValidateArray(): void
    {
        $type = ReflectionType::parse('iterable');
        $this->assertTrue($type->isValid([1, 2, 3]));
        $this->assertTrue($type->isValid(['a' => 1, 'b' => 2]));
    }

    public function testValidateIterator(): void
    {
        $type = ReflectionType::parse('iterable');
        $iterator = new \ArrayIterator([1, 2, 3]);
        $this->assertTrue($type->isValid($iterator));
    }

    public function testValidateTraversable(): void
    {
        $type = ReflectionType::parse('iterable');
        $iteratorAggregate = new class () implements \IteratorAggregate {
            public function getIterator(): \Traversable
            {
                return new \ArrayIterator([1, 2, 3]);
            }
        };
        $this->assertTrue($type->isValid($iteratorAggregate));
    }

    public function testValidateInvalidValue(): void
    {
        $type = ReflectionType::parse('iterable');
        $this->assertFalse($type->isValid('not iterable'));
        $this->assertFalse($type->isValid(123));
        $this->assertFalse($type->isValid(true));
        $this->assertFalse($type->isValid(new \stdClass()));
    }

    public function testSanitizeReturnsSame(): void
    {
        $type = ReflectionType::parse('iterable');
        $array = [1, 2, 3];
        $this->assertSame($array, $type->sanitize($array));
    }

    public function testSanitizeInvalidValueReturnsSame(): void
    {
        $type = ReflectionType::parse('iterable');
        // 无效值原样返回
        $this->assertSame('not iterable', $type->sanitize('not iterable'));
    }

    public function testValidateNullableIterable(): void
    {
        $type = ReflectionType::parse('?iterable');
        $this->assertTrue($type->isValid(null));
        $this->assertTrue($type->isValid([1, 2, 3]));
    }

    public function testSanitizeNullableIterable(): void
    {
        $type = ReflectionType::parse('?iterable');
        $this->assertNull($type->sanitize(null));
        $array = [1, 2, 3];
        $this->assertSame($array, $type->sanitize($array));
    }
}
