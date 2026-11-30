<?php

declare(strict_types=1);

namespace kuiper\reflection\parser;

use kuiper\reflection\parser\PhpstanTypeParser;
use kuiper\reflection\ReflectionType;
use kuiper\reflection\type\ShapedArrayType;
use PHPUnit\Framework\TestCase;

/**
 * PhpstanTypeParser shape array 类型测试.
 */
class PhpstanTypeParserShapeTest extends TestCase
{
    private PhpstanTypeParser $parser;

    protected function setUp(): void
    {
        $this->parser = new PhpstanTypeParser();
    }

    public function testParseSimpleArrayShape()
    {
        $type = $this->parser->parse('array{name: string, age: int}');

        $this->assertInstanceOf(ShapedArrayType::class, $type);
        $this->assertTrue($type->hasField('name'));
        $this->assertTrue($type->hasField('age'));
        $this->assertTrue($type->isSealed());
        $this->assertFalse($type->isList());
        $this->assertFalse($type->isNonEmpty());
    }

    public function testArrayShapeFieldTypes()
    {
        $type = $this->parser->parse('array{name: string, age: int}');

        $nameType = $type->getField('name');
        $ageType = $type->getField('age');

        $this->assertSame('string', $nameType->getName());
        $this->assertSame('int', $ageType->getName());
    }

    public function testArrayShapeTypeValidation()
    {
        $type = $this->parser->parse('array{name: string, age: int}');

        $this->assertTrue($type->isValid(['name' => 'John', 'age' => 30]));
        $this->assertTrue($type->isValid(['name' => 'John', 'age' => '30'])); // string is coerced to int
        $this->assertFalse($type->isValid(['name' => 'John'])); // missing age
        $this->assertFalse($type->isValid(['name' => 'John', 'age' => 30, 'extra' => 'data'])); // sealed
        $this->assertFalse($type->isValid(null)); // null not allowed
    }

    public function testParseListShape()
    {
        $type = $this->parser->parse('list{string, int}');

        $this->assertInstanceOf(ShapedArrayType::class, $type);
        $this->assertTrue($type->isList());
        $this->assertTrue($type->hasField(0));
        $this->assertTrue($type->hasField(1));
        $this->assertSame('string', $type->getField(0)->getName());
        $this->assertSame('int', $type->getField(1)->getName());
    }

    public function testListValidation()
    {
        $type = $this->parser->parse('list{string, int}');

        $this->assertTrue($type->isValid(['hello', 42]));
        $this->assertFalse($type->isValid(['hello', 'world'])); // second element should be int
        $this->assertFalse($type->isValid([])); // empty list
    }

    public function testParseNonEmptyArrayShape()
    {
        $type = $this->parser->parse('non-empty-array{name: string}');

        $this->assertInstanceOf(ShapedArrayType::class, $type);
        $this->assertTrue($type->isNonEmpty());
        $this->assertFalse($type->isValid([])); // empty not allowed
        $this->assertTrue($type->isValid(['name' => 'John']));
    }

    public function testParseNonEmptyListShape()
    {
        $type = $this->parser->parse('non-empty-list{string}');

        $this->assertInstanceOf(ShapedArrayType::class, $type);
        $this->assertTrue($type->isNonEmpty());
        $this->assertTrue($type->isList());
    }

    public function testParseOptionalFields()
    {
        $type = $this->parser->parse('array{name?: string, age: int}');

        $this->assertTrue($type->isFieldOptional('name'));
        $this->assertFalse($type->isFieldOptional('age'));

        $this->assertTrue($type->isValid(['age' => 30])); // name is optional
        $this->assertTrue($type->isValid(['name' => 'John', 'age' => 30]));
        $this->assertFalse($type->isValid([])); // age is required
    }

    public function testParseUnsealedArray()
    {
        $type = $this->parser->parse('array{name: string, ...}');

        $this->assertFalse($type->isSealed());
        $this->assertTrue($type->isValid(['name' => 'John']));
        $this->assertTrue($type->isValid(['name' => 'John', 'extra' => 'data']));
    }

    public function testParseObjectShape()
    {
        $type = $this->parser->parse('object{name: string, age: int}');

        $this->assertInstanceOf(\kuiper\reflection\type\ObjectShapeType::class, $type);
        $this->assertTrue($type->hasProperty('name'));
        $this->assertTrue($type->hasProperty('age'));
    }

    public function testObjectShapePropertyTypes()
    {
        $type = $this->parser->parse('object{name: string, age: int}');

        $nameType = $type->getProperty('name');
        $ageType = $type->getProperty('age');

        $this->assertSame('string', $nameType->getName());
        $this->assertSame('int', $ageType->getName());
    }

    public function testObjectShapeValidation()
    {
        $type = $this->parser->parse('object{name: string, age: int}');

        $obj = new \stdClass();
        $obj->name = 'John';
        $obj->age = 30;

        $this->assertTrue($type->isValid($obj));
        $this->assertFalse($type->isValid(['name' => 'John', 'age' => 30])); // not an object
        $this->assertFalse($type->isValid(new \stdClass())); // missing properties
    }

    public function testNestedArrayShape()
    {
        $type = $this->parser->parse('array{name: string, metadata: array{created_at: string, updated_at: string}}');

        $this->assertTrue($type->hasField('name'));
        $this->assertTrue($type->hasField('metadata'));

        $metadataType = $type->getField('metadata');
        $this->assertInstanceOf(ShapedArrayType::class, $metadataType);
        $this->assertTrue($metadataType->hasField('created_at'));
        $this->assertTrue($metadataType->hasField('updated_at'));
    }

    public function testNullableArrayShape()
    {
        $type = $this->parser->parse('?array{name: string, age: int}');

        $this->assertTrue($type->allowsNull());
        $this->assertTrue($type->isValid(null));
    }

    public function testNullableObjectShape()
    {
        $type = $this->parser->parse('?object{name: string, age: int}');

        $this->assertTrue($type->allowsNull());
        $this->assertTrue($type->isValid(null));
    }

    public function testArrayTypeConversion()
    {
        $type1 = $this->parser->parse('array{name: string, age: int}');
        $type2 = $this->parser->parse('array{name: string, age: int}');

        $this->assertTrue($type1->equals($type2));
    }

    public function testTypeStringRepresentation()
    {
        $type = $this->parser->parse('array{name: string, age: int}');
        $expected = 'array{name: string, age: int}';

        $this->assertSame($expected, (string) $type);
    }

    public function testListStringRepresentation()
    {
        $type = $this->parser->parse('list{string, int}');
        $expected = 'list{string, int}';

        $this->assertSame($expected, (string) $type);
    }

    public function testUnsealedStringRepresentation()
    {
        $type = $this->parser->parse('array{name: string, ...}');
        $expected = 'array{name: string, ...}';

        $this->assertSame($expected, (string) $type);
    }

    public function testOptionalStringRepresentation()
    {
        $type = $this->parser->parse('array{name?: string, age: int}');
        $expected = 'array{name?: string, age: int}';

        $this->assertSame($expected, (string) $type);
    }

    public function testObjectShapeStringRepresentation()
    {
        $type = $this->parser->parse('object{name: string, age: int}');
        $expected = 'object{name: string, age: int}';

        $this->assertSame($expected, (string) $type);
    }
}
