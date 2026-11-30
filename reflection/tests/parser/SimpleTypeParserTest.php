<?php

declare(strict_types=1);

namespace kuiper\reflection\parser;

use kuiper\reflection\parser\SimpleTypeParser;
use kuiper\reflection\type\ArrayType;
use kuiper\reflection\type\BooleanType;
use kuiper\reflection\type\CallableType;
use kuiper\reflection\type\ClassType;
use kuiper\reflection\type\CompositeType;
use kuiper\reflection\type\FloatType;
use kuiper\reflection\type\IntegerType;
use kuiper\reflection\type\IterableType;
use kuiper\reflection\type\MixedType;
use kuiper\reflection\type\NullType;
use kuiper\reflection\type\NumberType;
use kuiper\reflection\type\ObjectType;
use kuiper\reflection\type\ResourceType;
use kuiper\reflection\type\StringType;
use kuiper\reflection\type\VoidType;
use PHPUnit\Framework\TestCase;

class SimpleTypeParserTest extends TestCase
{
    // ========== forName() 静态方法测试 ==========

    public function testForNameWithEmptyString(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected an type string, got empty string');

        SimpleTypeParser::forName('');
    }

    /**
     * @dataProvider primitiveTypeProvider
     */
    public function testForNameWithPrimitiveTypes(string $typeString, string $expectedClass): void
    {
        $type = SimpleTypeParser::forName($typeString);

        $this->assertInstanceOf($expectedClass, $type);
        // mixed type always allows null
        if ('mixed' !== $typeString) {
            $this->assertFalse($type->allowsNull());
        } else {
            $this->assertTrue($type->allowsNull());
        }
    }

    public static function primitiveTypeProvider(): array
    {
        return [
            'boolean' => ['bool', BooleanType::class],
            'true' => ['true', BooleanType::class],
            'false' => ['false', BooleanType::class],
            'boolean_alias' => ['boolean', BooleanType::class],
            'integer' => ['int', IntegerType::class],
            'integer_alias' => ['integer', IntegerType::class],
            'string' => ['string', StringType::class],
            'float' => ['float', FloatType::class],
            'double' => ['double', FloatType::class],
            'array' => ['array', ArrayType::class],
            'callback' => ['callback', CallableType::class],
            'callable' => ['callable', CallableType::class],
            'void' => ['void', VoidType::class],
            'null' => ['null', NullType::class],
            'object' => ['object', ObjectType::class],
            'mixed' => ['mixed', MixedType::class],
            'number' => ['number', NumberType::class],
            'iterable' => ['iterable', IterableType::class],
            'resource' => ['resource', ResourceType::class],
        ];
    }

    /**
     * @dataProvider nullablePrimitiveTypeProvider
     */
    public function testForNameWithNullablePrimitiveTypes(string $typeString, bool $expectedNullability): void
    {
        $type = SimpleTypeParser::forName($typeString);

        $this->assertEquals($expectedNullability, $type->allowsNull());
    }

    public static function nullablePrimitiveTypeProvider(): array
    {
        return [
            ['?bool', true],
            ['?true', true],
            ['?false', true],
            ['?boolean', true],
            ['?int', true],
            ['?integer', true],
            ['?string', true],
            ['?float', true],
            ['?double', true],
            ['?array', true],
            ['?callback', true],
            ['?callable', true],
            ['?void', true],
            ['?object', true],
            ['?mixed', true], // mixed already allows null
            ['?number', true],
            ['?iterable', true],
            ['?resource', true],
        ];
    }

    public function testForNameWithNullablePrefixOverridesAllowsNull(): void
    {
        $type = SimpleTypeParser::forName('?string', true);

        $this->assertTrue($type->allowsNull());
    }

    public function testForNameWithArrayType(): void
    {
        $type = SimpleTypeParser::forName('string[]');

        $this->assertInstanceOf(ArrayType::class, $type);
        $this->assertEquals(1, $type->getDimension());
        $this->assertInstanceOf(StringType::class, $type->getValueType());
        $this->assertEquals('string[]', $type->getName());
    }

    public function testForNameWithMultiDimensionalArray(): void
    {
        $type = SimpleTypeParser::forName('int[][]');

        $this->assertInstanceOf(ArrayType::class, $type);
        $this->assertEquals(2, $type->getDimension());
        $this->assertInstanceOf(IntegerType::class, $type->getValueType());
        $this->assertEquals('int[][]', $type->getName());
    }

    public function testForNameWithThreeDimensionalArray(): void
    {
        $type = SimpleTypeParser::forName('float[][][]');

        $this->assertInstanceOf(ArrayType::class, $type);
        $this->assertEquals(3, $type->getDimension());
        $this->assertEquals('float[][][]', $type->getName());
    }

    public function testForNameWithNullableArrayType(): void
    {
        $type = SimpleTypeParser::forName('?string[]');

        $this->assertInstanceOf(ArrayType::class, $type);
        $this->assertTrue($type->allowsNull());
        $this->assertFalse($type->getValueType()->allowsNull());
    }

    public function testForNameWithNullableArrayTypeAndAllowsNullTrue(): void
    {
        $type = SimpleTypeParser::forName('?string[]', true);

        $this->assertTrue($type->allowsNull());
    }

    public function testForNameWithFullyQualifiedClassName(): void
    {
        $type = SimpleTypeParser::forName('\\stdClass');

        $this->assertInstanceOf(ClassType::class, $type);
        // ClassType preserves the leading backslash
        $this->assertEquals('\\stdClass', $type->getName());
    }

    public function testForNameWithClassName(): void
    {
        $type = SimpleTypeParser::forName('App\\Model\\User');

        $this->assertInstanceOf(ClassType::class, $type);
        $this->assertEquals('App\\Model\\User', $type->getName());
    }

    public function testForNameWithNullableClassName(): void
    {
        $type = SimpleTypeParser::forName('?App\\Model\\User');

        $this->assertInstanceOf(ClassType::class, $type);
        $this->assertTrue($type->allowsNull());
    }

    public function testForNameWithInvalidTypeString(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Expected an type string, got 'invalid type!'");

        SimpleTypeParser::forName('invalid type!');
    }

    public function testForNameWithInvalidClassName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Expected an type string/');

        SimpleTypeParser::forName('123Invalid');
    }

    public function testForNameWithClassNameStartingWithNumber(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SimpleTypeParser::forName('123\\Invalid');
    }

    // ========== isClassName() 静态方法测试 ==========

    /**
     * @dataProvider validClassNameProvider
     */
    public function testIsClassNameWithValidClass(string $className): void
    {
        $this->assertTrue(SimpleTypeParser::isClassName($className));
    }

    public static function validClassNameProvider(): array
    {
        return [
            'simple class' => ['stdClass'],
            'fully qualified' => ['\\stdClass'],
            'namespace' => ['App\\Model\\User'],
            'with numbers' => ['TestClass123'],
            'with underscore' => ['Test_Class'],
            'multiple namespace' => ['App\\Models\\User\\Profile'],
        ];
    }

    /**
     * @dataProvider invalidClassNameProvider
     */
    public function testIsClassNameWithInvalidName(string $invalidName): void
    {
        $this->assertFalse(SimpleTypeParser::isClassName($invalidName));
    }

    public static function invalidClassNameProvider(): array
    {
        return [
            'with spaces' => ['Invalid Class'],
            'starts with number' => ['123Class'],
            'special chars' => ['Class@Name'],
            'empty string' => [''],
            'array notation' => ['string[]'],
            'invalid char' => ['Class$Name'],
            'only backslash' => ['\\'],
        ];
    }

    // ========== parse() 实例方法测试 ==========

    public function testParseSimpleType(): void
    {
        $parser = new SimpleTypeParser();
        $type = $parser->parse('string');

        $this->assertInstanceOf(StringType::class, $type);
        $this->assertEquals('string', $type->getName());
    }

    public function testParseUnionType(): void
    {
        $parser = new SimpleTypeParser();
        $type = $parser->parse('string|int|bool');

        $this->assertInstanceOf(CompositeType::class, $type);
        $this->assertEquals('string|int|bool', $type->getName());
    }

    public function testParseNullableUnionType(): void
    {
        $parser = new SimpleTypeParser();
        $type = $parser->parse('string|int|null');

        // When there are 3 types including null, it remains a CompositeType
        // The allowsNull() checks if any component type allows null
        // Since NullType doesn't allow null (it IS null), this returns false
        $this->assertInstanceOf(CompositeType::class, $type);
        $this->assertFalse($type->allowsNull());

        // Verify that the type name includes null
        $this->assertEquals('string|int|null', $type->getName());
    }

    public function testParseComplexUnionType(): void
    {
        $parser = new SimpleTypeParser();
        $type = $parser->parse('string[]|int[]|array');

        $this->assertInstanceOf(CompositeType::class, $type);
        $this->assertCount(3, $type->getTypes());
    }

    public function testParseArrayInUnionType(): void
    {
        $parser = new SimpleTypeParser();
        $type = $parser->parse('array|string');

        $this->assertInstanceOf(CompositeType::class, $type);
    }

    public function testParseUnionWithClassTypes(): void
    {
        $parser = new SimpleTypeParser();
        $type = $parser->parse('stdClass|App\\Model\\User');

        $this->assertInstanceOf(CompositeType::class, $type);
        $types = $type->getTypes();
        $this->assertCount(2, $types);
        $this->assertInstanceOf(ClassType::class, $types[0]);
        $this->assertInstanceOf(ClassType::class, $types[1]);
    }

    public function testParseUnionWithNullableTypes(): void
    {
        $parser = new SimpleTypeParser();
        $type = $parser->parse('?string|?int');

        $this->assertInstanceOf(CompositeType::class, $type);
        $types = $type->getTypes();
        $this->assertCount(2, $types);
        $this->assertTrue($types[0]->allowsNull());
        $this->assertTrue($types[1]->allowsNull());
    }

    // ========== 单例模式测试 ==========

    public function testSingletonTypeCaching(): void
    {
        $type1 = SimpleTypeParser::forName('string');
        $type2 = SimpleTypeParser::forName('string');

        $this->assertSame($type1, $type2, 'Same type should return same instance');
    }

    public function testSingletonWithAllowsNullVariation(): void
    {
        $type1 = SimpleTypeParser::forName('string', false);
        $type2 = SimpleTypeParser::forName('string', true);

        $this->assertNotSame($type1, $type2, 'Different nullability should return different instances');

        $type3 = SimpleTypeParser::forName('string', true);
        $type4 = SimpleTypeParser::forName('string', true);

        $this->assertSame($type3, $type4, 'Same type and nullability should return same instance');
    }

    public function testSingletonNotUsedForArrayTypes(): void
    {
        $type1 = SimpleTypeParser::forName('string[]');
        $type2 = SimpleTypeParser::forName('string[]');

        $this->assertNotSame($type1, $type2, 'Array types should not use singleton (except for mixed array)');
    }

    public function testSingletonForMixedArray(): void
    {
        $type1 = SimpleTypeParser::forName('array');
        $type2 = SimpleTypeParser::forName('array');

        $this->assertSame($type1, $type2, 'array (mixed array) should use singleton');
    }

    public function testSingletonForClassType(): void
    {
        $type1 = SimpleTypeParser::forName('stdClass');
        $type2 = SimpleTypeParser::forName('stdClass');

        $this->assertSame($type1, $type2, 'Class types should use singleton');
    }

    public function testSingletonForClassTypeWithNamespace(): void
    {
        $type1 = SimpleTypeParser::forName('App\\Model\\User');
        $type2 = SimpleTypeParser::forName('App\\Model\\User');

        $this->assertSame($type1, $type2, 'Namespaced class types should use singleton');
    }

    public function testSingletonIsolationBetweenDifferentTypes(): void
    {
        $stringType = SimpleTypeParser::forName('string');
        $intType = SimpleTypeParser::forName('int');

        $this->assertNotSame($stringType, $intType, 'Different types should return different instances');
    }

    public function testSingletonWithNullableAndAllowsNullTrue(): void
    {
        $type1 = SimpleTypeParser::forName('?string');
        $type2 = SimpleTypeParser::forName('string', true);

        $this->assertSame($type1, $type2, '?string and string with allowsNull=true should be same');
    }

    // ========== Array type 特殊测试 ==========

    public function testArrayTypeValueTypeName(): void
    {
        $type = SimpleTypeParser::forName('string[]');

        $this->assertInstanceOf(ArrayType::class, $type);
        $valueType = $type->getValueType();
        $this->assertInstanceOf(StringType::class, $valueType);
        $this->assertEquals('string', $valueType->getName());
    }

    public function testMultiDimensionalArrayTypeValueTypes(): void
    {
        $type = SimpleTypeParser::forName('int[][]');

        $this->assertInstanceOf(ArrayType::class, $type);
        // ArrayType::create() flattens multidimensional arrays
        // So int[][] has dimension 2 and the value type is IntegerType (not ArrayType)
        $this->assertEquals(2, $type->getDimension());

        $valueType = $type->getValueType();
        // Due to flattening in ArrayType::create(), the value type is IntegerType
        $this->assertInstanceOf(IntegerType::class, $valueType);
    }

    public function testArrayAllowsNullIndependence(): void
    {
        $nullableArrayType = SimpleTypeParser::forName('?string[]');
        $nonNullableArrayType = SimpleTypeParser::forName('string[]');

        $this->assertTrue($nullableArrayType->allowsNull());
        $this->assertFalse($nonNullableArrayType->allowsNull());

        // Check that the value type is not nullable in both cases
        $this->assertFalse($nullableArrayType->getValueType()->allowsNull());
        $this->assertFalse($nonNullableArrayType->getValueType()->allowsNull());
    }

    // ========== 边界条件测试 ==========

    public function testForNameWithLeadingWhitespace(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SimpleTypeParser::forName(' string');
    }

    public function testForNameWithTrailingWhitespace(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SimpleTypeParser::forName('string ');
    }

    public function testForNameWithMixedCasePrimitiveType(): void
    {
        // Mixed case is treated as class name, not primitive type
        $type = SimpleTypeParser::forName('String');

        $this->assertInstanceOf(ClassType::class, $type);
        $this->assertEquals('String', $type->getName());
    }

    public function testForNameWithEmptyArrayNotation(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SimpleTypeParser::forName('[]');
    }

    public function testParseWithSingleType(): void
    {
        $parser = new SimpleTypeParser();
        $type = $parser->parse('string');

        $this->assertInstanceOf(StringType::class, $type);
    }

    public function testParseWithEmptyUnionType(): void
    {
        $parser = new SimpleTypeParser();

        $this->expectException(\InvalidArgumentException::class);

        $parser->parse('|');
    }
}
