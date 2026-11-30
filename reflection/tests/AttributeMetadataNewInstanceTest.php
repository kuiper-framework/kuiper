<?php

declare(strict_types=1);

namespace kuiper\reflection;

use kuiper\reflection\analysis\AttributeMetadata;
use PHPUnit\Framework\TestCase;

class AttributeMetadataNewInstanceTest extends TestCase
{
    public function testNewInstanceWithSimpleAttribute(): void
    {
        // Create a test attribute class
        $attributeClass = 'TestAttribute_'.uniqid();
        eval("
            #[\\Attribute(\\Attribute::TARGET_CLASS)]
            class $attributeClass {
                public function __construct(public readonly string \$value = '') {}
            }
        ");

        // Create metadata from static analysis
        $metadata = new AttributeMetadata(
            $attributeClass,
            [
                ['type' => 'scalar', 'value' => 'test', 'name' => 'value'],
            ]
        );

        // Create attribute instance
        $instance = $metadata->newInstance();

        $this->assertInstanceOf($attributeClass, $instance);
        $this->assertEquals('test', $instance->value);
    }

    public function testNewInstanceWithMultipleArguments(): void
    {
        $attributeClass = 'RouteAttribute_'.uniqid();
        eval("
            #[\\Attribute(\\Attribute::TARGET_CLASS)]
            class $attributeClass {
                public function __construct(
                    public readonly string \$path,
                    public readonly array \$methods
                ) {}
            }
        ");

        $metadata = new AttributeMetadata(
            $attributeClass,
            [
                ['type' => 'scalar', 'value' => '/users', 'name' => 'path'],
                ['type' => 'array', 'value' => ['GET', 'POST'], 'name' => 'methods'],
            ]
        );

        $instance = $metadata->newInstance();

        $this->assertEquals('/users', $instance->path);
        $this->assertEquals(['GET', 'POST'], $instance->methods);
    }

    public function testNewInstanceWithNoArguments(): void
    {
        $attributeClass = 'ComponentAttribute_'.uniqid();
        eval("
            #[\\Attribute(\\Attribute::TARGET_CLASS)]
            class $attributeClass {}
        ");

        $metadata = new AttributeMetadata($attributeClass, []);

        $instance = $metadata->newInstance();

        $this->assertInstanceOf($attributeClass, $instance);
    }

    public function testNewInstanceThrowsExceptionWhenAttributeNotFound(): void
    {
        $this->expectException(\ReflectionException::class);
        $this->expectExceptionMessage("Attribute class 'NonExistentAttribute' does not exist");

        $metadata = new AttributeMetadata('NonExistentAttribute', []);
        $metadata->newInstance();
    }

    public function testNewInstanceWithConstantArgument(): void
    {
        $attributeClass = 'EntityAttribute_'.uniqid();
        eval("
            #[\\Attribute(\\Attribute::TARGET_CLASS)]
            class $attributeClass {
                public function __construct(public readonly bool \$readonly) {}
            }
        ");

        $metadata = new AttributeMetadata(
            $attributeClass,
            [
                ['type' => 'constant', 'value' => 'true', 'name' => 'readonly'],
            ]
        );

        $instance = $metadata->newInstance();
        $this->assertTrue($instance->readonly);
    }

    public function testNewInstanceWithClassConstant(): void
    {
        // Create a class with a constant
        $constantClass = 'ConstantClass_'.uniqid();
        eval("
            class $constantClass {
                public const VALUE = 'test-value';
            }
        ");

        $attributeClass = 'ConfigAttribute_'.uniqid();
        eval("
            #[\\Attribute(\\Attribute::TARGET_CLASS)]
            class $attributeClass {
                public function __construct(public readonly string \$value) {}
            }
        ");

        $metadata = new AttributeMetadata(
            $attributeClass,
            [
                ['type' => 'class_constant', 'class' => $constantClass, 'constant' => 'VALUE', 'name' => 'value'],
            ]
        );

        $instance = $metadata->newInstance();
        $this->assertEquals('test-value', $instance->value);
    }

    public function testNewInstanceWithPositionalArguments(): void
    {
        $attributeClass = 'CacheAttribute_'.uniqid();
        eval("
            #[\\Attribute(\\Attribute::TARGET_CLASS)]
            class $attributeClass {
                public function __construct(
                    public readonly int \$ttl,
                    public readonly string \$key
                ) {}
            }
        ");

        $metadata = new AttributeMetadata(
            $attributeClass,
            [
                ['type' => 'scalar', 'value' => 3600, 'name' => null],
                ['type' => 'scalar', 'value' => 'cache_key', 'name' => null],
            ]
        );

        $instance = $metadata->newInstance();
        $this->assertEquals(3600, $instance->ttl);
        $this->assertEquals('cache_key', $instance->key);
    }
}
