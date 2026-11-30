<?php

declare(strict_types=1);

namespace kuiper\reflection;

use kuiper\reflection\analysis\AttributeMetadata;
use kuiper\reflection\analysis\ClassMetadata;
use PHPUnit\Framework\TestCase;

class ClassMetadataAttributeTest extends TestCase
{
    public function testGetAttributesReturnsEmptyArrayWhenNoAttributes(): void
    {
        $metadata = new ClassMetadata(
            'App\\Test',
            'App',
            '/path/to/Test.php'
        );

        $this->assertEquals([], $metadata->getAttributes());
    }

    public function testGetAttributesReturnsAllAttributes(): void
    {
        $attr1 = new AttributeMetadata('Component');
        $attr2 = new AttributeMetadata('Route', [
            ['type' => 'scalar', 'value' => '/test', 'name' => 'path'],
        ]);

        $metadata = new ClassMetadata(
            'App\\Test',
            'App',
            '/path/to/Test.php',
            'class',
            null,
            [],
            [],
            false,
            false,
            false,
            [$attr1, $attr2]
        );

        $attributes = $metadata->getAttributes();

        $this->assertCount(2, $attributes);
        $this->assertEquals('Component', $attributes[0]->getName());
        $this->assertEquals('Route', $attributes[1]->getName());
    }

    public function testGetAttributesByNameWithoutFilter(): void
    {
        $attr1 = new AttributeMetadata('Component');
        $attr2 = new AttributeMetadata('Route');

        $metadata = new ClassMetadata(
            'App\\Test',
            'App',
            '/path/to/Test.php',
            'class',
            null,
            [],
            [],
            false,
            false,
            false,
            [$attr1, $attr2]
        );

        $attributes = $metadata->getAttributes();

        $this->assertCount(2, $attributes);
    }

    public function testGetAttributesByNameWithFilter(): void
    {
        $attr1 = new AttributeMetadata('Component');
        $attr2 = new AttributeMetadata('Route');

        $metadata = new ClassMetadata(
            'App\\Test',
            'App',
            '/path/to/Test.php',
            'class',
            null,
            [],
            [],
            false,
            false,
            false,
            [$attr1, $attr2]
        );

        $attributes = $metadata->getAttributes('Component');

        $this->assertCount(1, $attributes);
        $this->assertEquals('Component', $attributes[0]->getName());
    }

    public function testHasAttributeReturnsTrueWhenExists(): void
    {
        $attr = new AttributeMetadata('Component');

        $metadata = new ClassMetadata(
            'App\\Test',
            'App',
            '/path/to/Test.php',
            'class',
            null,
            [],
            [],
            false,
            false,
            false,
            [$attr]
        );

        $this->assertTrue($metadata->hasAttribute('Component'));
    }

    public function testHasAttributeReturnsFalseWhenNotExists(): void
    {
        $attr = new AttributeMetadata('Route');

        $metadata = new ClassMetadata(
            'App\\Test',
            'App',
            '/path/to/Test.php',
            'class',
            null,
            [],
            [],
            false,
            false,
            false,
            [$attr]
        );

        $this->assertFalse($metadata->hasAttribute('Component'));
    }

    public function testToArrayIncludesAttributes(): void
    {
        $attr = new AttributeMetadata('Component', [
            ['type' => 'scalar', 'value' => 'test', 'name' => null],
        ]);

        $metadata = new ClassMetadata(
            'App\\Test',
            'App',
            '/path/to/Test.php',
            'class',
            null,
            [],
            [],
            false,
            false,
            false,
            [$attr]
        );

        $array = $metadata->toArray();

        $this->assertArrayHasKey('attributes', $array);
        $this->assertCount(1, $array['attributes']);
        $this->assertEquals('Component', $array['attributes'][0]['name']);
    }

    public function testFromArrayWithoutAttributes(): void
    {
        $data = [
            'className' => 'App\\Test',
            'namespace' => 'App',
            'fileName' => '/path/to/Test.php',
            'type' => 'class',
        ];

        $metadata = ClassMetadata::fromArray($data);

        $this->assertEquals([], $metadata->getAttributes());
    }

    public function testFromArrayWithAttributes(): void
    {
        $data = [
            'className' => 'App\\Test',
            'namespace' => 'App',
            'fileName' => '/path/to/Test.php',
            'type' => 'class',
            'attributes' => [
                [
                    'name' => 'Component',
                    'arguments' => [
                        ['type' => 'scalar', 'value' => 'test', 'name' => null],
                    ],
                ],
            ],
        ];

        $metadata = ClassMetadata::fromArray($data);

        $this->assertCount(1, $metadata->getAttributes());
        $this->assertEquals('Component', $metadata->getAttributes()[0]->getName());
    }

    public function testSerializationRoundTrip(): void
    {
        $attr1 = new AttributeMetadata('Component');
        $attr2 = new AttributeMetadata('Route', [
            ['type' => 'scalar', 'value' => '/test', 'name' => 'path'],
        ]);

        $original = new ClassMetadata(
            'App\\Test',
            'App',
            '/path/to/Test.php',
            'class',
            null,
            ['Serializable'],
            [],
            false,
            false,
            false,
            [$attr1, $attr2]
        );

        $array = $original->toArray();
        $restored = ClassMetadata::fromArray($array);

        $this->assertEquals($original->getClassName(), $restored->getClassName());
        $this->assertEquals($original->getAttributes(), $restored->getAttributes());
        $this->assertEquals($original->getAttributes()[0]->getName(), $restored->getAttributes()[0]->getName());
        $this->assertEquals($original->getAttributes()[1]->getArguments(), $restored->getAttributes()[1]->getArguments());
    }
}
