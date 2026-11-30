<?php

declare(strict_types=1);

namespace kuiper\reflection;

use kuiper\reflection\ReflectionType;
use PHPUnit\Framework\TestCase;

class ArrayTypeFilterTest extends TestCase
{
    public function testValidateEmptyArray(): void
    {
        $type = ReflectionType::parse('array<string>');
        $this->assertTrue($type->isValid([]));
    }

    public function testValidateSingleDimensionalArray(): void
    {
        $type = ReflectionType::parse('array<int>');
        $this->assertTrue($type->isValid([1, 2, 3]));
        $this->assertFalse($type->isValid(['a', 'b']));
    }

    public function testValidateMultiDimensionalArray(): void
    {
        $type = ReflectionType::parse('array<array<string>>');
        $this->assertTrue($type->isValid([['a', 'b'], ['c', 'd']]));
        $this->assertFalse($type->isValid([['a', 1], ['c', 'd']]));
    }

    public function testValidateNonArrayValue(): void
    {
        $type = ReflectionType::parse('array<int>');
        $this->assertFalse($type->isValid('not an array'));
        $this->assertFalse($type->isValid(123));
        $this->assertFalse($type->isValid(null));
    }

    public function testSanitizeSingleDimensionalArray(): void
    {
        $type = ReflectionType::parse('array<int>');
        $result = $type->sanitize(['1', '2', '3']);
        $this->assertEquals([1, 2, 3], $result);
        $this->assertIsInt($result[0]);
        $this->assertIsInt($result[1]);
        $this->assertIsInt($result[2]);
    }

    public function testSanitizeMultiDimensionalArray(): void
    {
        $type = ReflectionType::parse('array<array<int>>');
        $result = $type->sanitize([['1', '2'], ['3', '4']]);
        $this->assertEquals([[1, 2], [3, 4]], $result);
    }

    public function testSanitizeWithNull(): void
    {
        $type = ReflectionType::parse('array<int>');
        $result = $type->sanitize(null);
        $this->assertEquals([], $result);
    }

    public function testSanitizeWithNonArrayThrowsException(): void
    {
        $type = ReflectionType::parse('array<int>');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected array, got');
        $type->sanitize('not an array');
    }

    public function testSanitizePreservesKeys(): void
    {
        $type = ReflectionType::parse('array<int>');
        $result = $type->sanitize(['a' => '1', 'b' => '2']);
        $this->assertEquals(['a' => 1, 'b' => 2], $result);
    }

    public function testMaxRecursionDepth(): void
    {
        // 创建一个超过最大深度的数组类型
        $typeString = 'string';
        for ($i = 0; $i < 102; ++$i) {
            $typeString = 'array<' . $typeString . '>';
        }

        $type = ReflectionType::parse($typeString);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/exceeds maximum allowed depth/');
        $type->isValid([]);
    }

    public function testValidateNullableArrayType(): void
    {
        $type = ReflectionType::parse('?array<int>');
        $this->assertTrue($type->isValid(null));
        $this->assertTrue($type->isValid([1, 2, 3]));
        $this->assertFalse($type->isValid(['a', 'b']));
    }

    public function testSanitizeNullableArrayType(): void
    {
        $type = ReflectionType::parse('?array<int>');
        $this->assertNull($type->sanitize(null));
        $this->assertEquals([1, 2, 3], $type->sanitize(['1', '2', '3']));
    }

    public function testValidateArrayTypeWithObjectElements(): void
    {
        $type = ReflectionType::parse('array<\\stdClass>');
        $obj1 = new \stdClass();
        $obj1->name = 'test1';
        $obj2 = new \stdClass();
        $obj2->name = 'test2';

        $this->assertTrue($type->isValid([$obj1, $obj2]));
        $this->assertFalse($type->isValid([1, 2, 3]));
    }

    public function testSanitizeArrayTypeWithObjectElements(): void
    {
        $type = ReflectionType::parse('array<\\stdClass>');
        $obj = new \stdClass();
        $obj->name = 'test';

        $result = $type->sanitize([$obj]);
        $this->assertCount(1, $result);
        $this->assertEquals('test', $result[0]->name);
    }
}
