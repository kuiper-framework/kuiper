<?php

declare(strict_types=1);

namespace kuiper\reflection;

use kuiper\reflection\analysis\ClassMetadata;
use PHPUnit\Framework\TestCase;

class ClassMetadataGetAttributesFlagsTest extends TestCase
{
    public function testGetAttributesWithNoParameters(): void
    {
        $attr1 = new \kuiper\reflection\analysis\AttributeMetadata('Component');
        $attr2 = new \kuiper\reflection\analysis\AttributeMetadata('Route');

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

        $attrs = $metadata->getAttributes();

        $this->assertCount(2, $attrs);
    }

    public function testGetAttributesWithNameOnly(): void
    {
        $attr1 = new \kuiper\reflection\analysis\AttributeMetadata('Component');
        $attr2 = new \kuiper\reflection\analysis\AttributeMetadata('Route');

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

        $attrs = $metadata->getAttributes('Component');

        $this->assertCount(1, $attrs);
        $this->assertEquals('Component', $attrs[0]->getName());
    }

    public function testGetAttributesWithInstanceOfFlag(): void
    {
        // Create a base attribute class
        $baseAttributeClass = 'BaseAttribute_'.uniqid();
        eval("
            #[\\Attribute(\\Attribute::TARGET_CLASS)]
            class $baseAttributeClass {}
        ");

        // Create a child attribute class
        $childAttributeClass = 'ChildAttribute_'.uniqid();
        eval("
            #[\\Attribute(\\Attribute::TARGET_CLASS)]
            class $childAttributeClass extends $baseAttributeClass {}
        ");

        // Create another attribute
        $otherAttributeClass = 'OtherAttribute_'.uniqid();
        eval("
            #[\\Attribute(\\Attribute::TARGET_CLASS)]
            class $otherAttributeClass {}
        ");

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
            [
                new \kuiper\reflection\analysis\AttributeMetadata($childAttributeClass),
                new \kuiper\reflection\analysis\AttributeMetadata($otherAttributeClass),
            ]
        );

        // Test with IS_INSTANCEOF flag - should return child attribute
        $attrs = $metadata->getAttributes($baseAttributeClass, \ReflectionAttribute::IS_INSTANCEOF);

        $this->assertCount(1, $attrs);
        $this->assertEquals($childAttributeClass, $attrs[0]->getName());
    }

    public function testGetAttributesWithInstanceOfFlagNoMatch(): void
    {
        $attr1 = new \kuiper\reflection\analysis\AttributeMetadata('Component');
        $attr2 = new \kuiper\reflection\analysis\AttributeMetadata('Route');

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

        // Test with IS_INSTANCEOF flag - should return empty as no inheritance
        $attrs = $metadata->getAttributes('NonExistentBase', \ReflectionAttribute::IS_INSTANCEOF);

        $this->assertCount(0, $attrs);
    }

    public function testGetAttributesDefaultBehaviorExactMatch(): void
    {
        $attr1 = new \kuiper\reflection\analysis\AttributeMetadata('Component');
        $attr2 = new \kuiper\reflection\analysis\AttributeMetadata('Route');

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

        // Default behavior (flags = 0) - exact match only
        $attrs = $metadata->getAttributes('Component', 0);

        $this->assertCount(1, $attrs);
        $this->assertEquals('Component', $attrs[0]->getName());
    }

    public function testGetAttributesReturnsEmptyArrayWhenNoMatch(): void
    {
        $attr = new \kuiper\reflection\analysis\AttributeMetadata('Component');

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

        $attrs = $metadata->getAttributes('NonExistent');

        $this->assertCount(0, $attrs);
    }

    public function testGetAttributesPreservesOrder(): void
    {
        $attr1 = new \kuiper\reflection\analysis\AttributeMetadata('FirstAttribute');
        $attr2 = new \kuiper\reflection\analysis\AttributeMetadata('SecondAttribute');
        $attr3 = new \kuiper\reflection\analysis\AttributeMetadata('ThirdAttribute');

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
            [$attr1, $attr2, $attr3]
        );

        $attrs = $metadata->getAttributes();

        $this->assertCount(3, $attrs);
        $this->assertEquals('FirstAttribute', $attrs[0]->getName());
        $this->assertEquals('SecondAttribute', $attrs[1]->getName());
        $this->assertEquals('ThirdAttribute', $attrs[2]->getName());
    }
}
