<?php

declare(strict_types=1);

namespace kuiper\reflection;

use kuiper\reflection\ReflectionType;
use PHPUnit\Framework\TestCase;

class ReflectionTypeTest extends TestCase
{
    public function testParsePrimitiveTypes(): void
    {
        $this->assertEquals('string', ReflectionType::parse('string')->getName());
        $this->assertEquals('int', ReflectionType::parse('int')->getName());
        $this->assertEquals('bool', ReflectionType::parse('bool')->getName());
        $this->assertEquals('float', ReflectionType::parse('float')->getName());
    }

    public function testParseArrayTypes(): void
    {
        $type = ReflectionType::parse('array<string>');
        $this->assertTrue($type->isArray());
        $this->assertEquals('string[]', $type->getName());
    }

    public function testParseNullableTypes(): void
    {
        $type = ReflectionType::parse('?string');
        $this->assertTrue($type->allowsNull());
        $this->assertEquals('?string', (string) $type);
    }

    public function testParseUnionTypes(): void
    {
        $type = ReflectionType::parse('string|int');
        $this->assertTrue($type->isComposite());
        $this->assertEquals('string|int', $type->getName());
    }

    public function testValidateArrayType(): void
    {
        $type = ReflectionType::parse('array<int>');
        $this->assertTrue($type->isValid([1, 2, 3]));
        $this->assertFalse($type->isValid(['a', 'b']));
    }

    public function testValidateNullableType(): void
    {
        $type = ReflectionType::parse('?string');
        $this->assertTrue($type->isValid(null));
        $this->assertTrue($type->isValid('test'));
        $this->assertFalse($type->isValid(123));
    }

    public function testValidateTypeWithNull(): void
    {
        $type = ReflectionType::parse('string');
        $this->assertFalse($type->isValid(null));
        $this->assertTrue($type->isValid(''));
        $this->assertTrue($type->isValid('test'));
    }

    public function testSanitizeArrayType(): void
    {
        $type = ReflectionType::parse('array<int>');
        $result = $type->sanitize(['1', '2', '3']);
        $this->assertEquals([1, 2, 3], $result);
    }

    public function testSanitizeArrayTypeWithNull(): void
    {
        $type = ReflectionType::parse('array<int>');
        $result = $type->sanitize(null);
        $this->assertEquals([], $result);
    }

    public function testSanitizeInvalidArrayType(): void
    {
        $type = ReflectionType::parse('array<int>');

        $this->expectException(\InvalidArgumentException::class);
        $type->sanitize('not an array');
    }

    public function testSanitizeNullableType(): void
    {
        $type = ReflectionType::parse('?string');
        $this->assertNull($type->sanitize(null));
        $this->assertEquals('test', $type->sanitize('test'));
    }

    public function testParseEmptyTypeString(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Type string cannot be empty');
        ReflectionType::parse('');
    }

    public function testParseWhitespaceOnlyTypeString(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Type string cannot be empty');
        ReflectionType::parse('   ');
    }

    public function testParseMultiDimensionalArrayType(): void
    {
        $type = ReflectionType::parse('array<array<string>>');
        $this->assertTrue($type->isArray());
        $this->assertEquals(2, $type->getDimension());
        $this->assertEquals('string[][]', $type->getName());
    }

    public function testValidateMultiDimensionalArray(): void
    {
        $type = ReflectionType::parse('array<array<string>>');
        $this->assertTrue($type->isValid([['a', 'b'], ['c', 'd']]));
        $this->assertFalse($type->isValid([['a', 1], ['c', 'd']]));
    }

    public function testSanitizeMultiDimensionalArray(): void
    {
        $type = ReflectionType::parse('array<array<int>>');
        $result = $type->sanitize([['1', '2'], ['3', '4']]);
        $this->assertEquals([[1, 2], [3, 4]], $result);
    }

    public function testExceedMaxRecursionDepth(): void
    {
        // 创建 101 维数组类型 - using array<array<...>> notation
        $typeString = 'string';
        for ($i = 0; $i < 101; ++$i) {
            $typeString = 'array<' . $typeString . '>';
        }

        $type = ReflectionType::parse($typeString);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('exceeds maximum allowed depth');
        $type->isValid([]);
    }

    public function testFromPhpNamedType(): void
    {
        $reflection = new \ReflectionMethod(self::class, 'testParsePrimitiveTypes');
        $returnType = ReflectionType::fromPhpType($reflection->getReturnType());
        $this->assertEquals('void', $returnType->getName());
    }

    public function testFromPhpUnionType(): void
    {
        if (PHP_VERSION_ID < 80000) {
            $this->markTestSkipped('Union types require PHP 8.0+');
        }

        eval('
            namespace test\\ns;
            class TestClass {
                public function test(): string|int|null {}
            }
        ');

        $reflection = new \ReflectionMethod('test\\ns\\TestClass', 'test');
        $returnType = ReflectionType::fromPhpType($reflection->getReturnType());
        $this->assertTrue($returnType->isComposite());
    }

    public function testDescribe(): void
    {
        $this->assertEquals('string', ReflectionType::describe('test'));
        $this->assertEquals('int', ReflectionType::describe(123));
        $this->assertEquals('array', ReflectionType::describe([]));
        $this->assertEquals('null', ReflectionType::describe(null));
        $this->assertEquals('stdClass', ReflectionType::describe(new \stdClass()));
    }

    public function testWithAllowsNull(): void
    {
        $type = ReflectionType::parse('string');
        $nullableType = $type->withAllowsNull(true);
        $this->assertTrue($nullableType->allowsNull());
        $this->assertSame($type, $type->withAllowsNull(false));
    }

    public function testEquals(): void
    {
        $type1 = ReflectionType::parse('string');
        $type2 = ReflectionType::parse('string');
        $type3 = ReflectionType::parse('int');

        $this->assertTrue($type1->equals($type2));
        $this->assertFalse($type1->equals($type3));
    }

    public function testEqualsWithNullability(): void
    {
        $type1 = ReflectionType::parse('string');
        $type2 = ReflectionType::parse('?string');

        $this->assertFalse($type1->equals($type2));
    }

    public function testEqualsArrayTypes(): void
    {
        $type1 = ReflectionType::parse('array<int>');
        $type2 = ReflectionType::parse('array<int>');
        $type3 = ReflectionType::parse('array<string>');
        $type4 = ReflectionType::parse('array<array<int>>');

        $this->assertTrue($type1->equals($type2));
        $this->assertFalse($type1->equals($type3));
        $this->assertFalse($type1->equals($type4));
    }

    public function testEqualsMultiDimensionalArrayTypes(): void
    {
        $type1 = ReflectionType::parse('array<array<string>>');
        $type2 = ReflectionType::parse('array<array<string>>');

        $this->assertTrue($type1->equals($type2));
    }
}
