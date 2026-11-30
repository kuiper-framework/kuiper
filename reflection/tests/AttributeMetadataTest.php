<?php

declare(strict_types=1);

namespace kuiper\reflection;

use kuiper\reflection\analysis\AttributeMetadata;
use PHPUnit\Framework\TestCase;

class AttributeMetadataTest extends TestCase
{
    public function testCreateWithEmptyArguments(): void
    {
        $attr = new AttributeMetadata('App\\Attribute\\Component');

        $this->assertEquals('App\\Attribute\\Component', $attr->getName());
        $this->assertEquals([], $attr->getArguments());
    }

    public function testCreateWithArguments(): void
    {
        $arguments = [
            ['type' => 'scalar', 'value' => 'test', 'name' => null],
            ['type' => 'scalar', 'value' => 123, 'name' => 'id'],
        ];
        $attr = new AttributeMetadata('App\\Attribute\\Route', $arguments);

        $this->assertEquals('App\\Attribute\\Route', $attr->getName());
        $this->assertEquals($arguments, $attr->getArguments());
    }

    public function testToArrayAndBack(): void
    {
        $arguments = [
            ['type' => 'scalar', 'value' => '/users', 'name' => 'path'],
            ['type' => 'array', 'value' => ['GET', 'POST'], 'name' => 'methods'],
        ];
        $original = new AttributeMetadata('App\\Attribute\\Route', $arguments);

        $array = $original->toArray();
        $restored = AttributeMetadata::fromArray($array);

        $this->assertEquals($original->getName(), $restored->getName());
        $this->assertEquals($original->getArguments(), $restored->getArguments());
    }

    public function testFromArrayWithMissingArguments(): void
    {
        $data = ['name' => 'App\\Attribute\\Component'];
        $attr = AttributeMetadata::fromArray($data);

        $this->assertEquals('App\\Attribute\\Component', $attr->getName());
        $this->assertEquals([], $attr->getArguments());
    }

    public function testToArrayStructure(): void
    {
        $arguments = [
            ['type' => 'scalar', 'value' => 'value', 'name' => null],
        ];
        $attr = new AttributeMetadata('TestAttribute', $arguments);

        $array = $attr->toArray();

        $this->assertArrayHasKey('name', $array);
        $this->assertArrayHasKey('arguments', $array);
        $this->assertEquals('TestAttribute', $array['name']);
        $this->assertEquals($arguments, $array['arguments']);
    }

    public function testArgumentWithName(): void
    {
        $arguments = [
            ['type' => 'scalar', 'value' => 'test-value', 'name' => 'paramName'],
        ];
        $attr = new AttributeMetadata('TestAttribute', $arguments);

        $this->assertEquals('paramName', $attr->getArguments()[0]['name']);
    }

    public function testArgumentWithoutName(): void
    {
        $arguments = [
            ['type' => 'scalar', 'value' => 'positional-value', 'name' => null],
        ];
        $attr = new AttributeMetadata('TestAttribute', $arguments);

        $this->assertNull($attr->getArguments()[0]['name']);
    }
}
