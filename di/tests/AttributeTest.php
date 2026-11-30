<?php

declare(strict_types=1);

namespace kuiper\di\tests;

use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Component;
use kuiper\di\attribute\Configuration;
use kuiper\di\attribute\Service;
use PHPUnit\Framework\TestCase;

class AttributeTest extends TestCase
{
    // Component 属性类测试
    public function testComponentAttribute(): void
    {
        $attribute = new Component();
        $this->assertInstanceOf(Component::class, $attribute);
    }

    // Service 属性类测试
    public function testServiceAttribute(): void
    {
        $attribute = new Service();
        $this->assertInstanceOf(Service::class, $attribute);
        $this->assertInstanceOf(Component::class, $attribute);
    }

    public function testServiceInheritance(): void
    {
        $attribute = new Service();
        $this->assertInstanceOf(Component::class, $attribute);
    }

    // Configuration 属性类测试
    public function testConfigurationAttribute(): void
    {
        $attribute = new Configuration();
        $this->assertInstanceOf(Configuration::class, $attribute);
        $this->assertInstanceOf(Component::class, $attribute);
    }

    public function testConfigurationWithEmptyDependsOn(): void
    {
        $attribute = new Configuration();
        $this->assertSame([], $attribute->getDependsOn());
    }

    public function testConfigurationWithDependsOn(): void
    {
        $dependsOn = ['App\\Config\\DatabaseConfig', 'App\\Config\\CacheConfig'];
        $attribute = new Configuration($dependsOn);
        $this->assertSame($dependsOn, $attribute->getDependsOn());
    }

    public function testConfigurationGetDependsOn(): void
    {
        $dependsOn = ['TestConfig1', 'TestConfig2'];
        $attribute = new Configuration($dependsOn);

        $this->assertSame($dependsOn, $attribute->getDependsOn());
        $this->assertIsArray($attribute->getDependsOn());
    }

    public function testConfigurationDependsOnIsReadonly(): void
    {
        $dependsOn = ['Config1'];
        $attribute = new Configuration($dependsOn);

        $reflectionClass = new \ReflectionClass($attribute);
        $property = $reflectionClass->getProperty('dependsOn');
        $this->assertTrue($property->isReadOnly());
    }

    // Bean 属性类测试
    public function testBeanAttributeWithNullName(): void
    {
        $attribute = new Bean();
        $this->assertNull($attribute->getName());
    }

    public function testBeanAttributeWithName(): void
    {
        $attribute = new Bean('customBean');
        $this->assertSame('customBean', $attribute->getName());
    }

    public function testBeanGetName(): void
    {
        $attribute = new Bean('testBean');
        $this->assertSame('testBean', $attribute->getName());
    }

    public function testBeanNameParameter(): void
    {
        $name = 'myCustomBeanName';
        $attribute = new Bean($name);

        $this->assertSame($name, $attribute->getName());
        $this->assertIsString($attribute->getName());
    }

    public function testBeanNameIsNullWhenNotProvided(): void
    {
        $attribute = new Bean();
        $this->assertNull($attribute->getName());
    }

    public function testBeanNameParameterCanBeEmptyString(): void
    {
        $attribute = new Bean('');
        $this->assertSame('', $attribute->getName());
        $this->assertIsString($attribute->getName());
    }

}
