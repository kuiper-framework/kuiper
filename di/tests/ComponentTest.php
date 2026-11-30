<?php

declare(strict_types=1);

namespace kuiper\di\tests;

use kuiper\di\attribute\Component;
use kuiper\di\attribute\Service;
use kuiper\di\Component as ComponentEntity;
use kuiper\reflection\analysis\ClassMetadata;
use PHPUnit\Framework\TestCase;

class ComponentTest extends TestCase
{
    public function testConstructorAndGetters(): void
    {
        $attribute = new Component();
        $classMetadata = $this->createClassMetadata($this->TestClass());
        $component = new ComponentEntity($attribute, $classMetadata);

        $this->assertSame($attribute, $component->getComponentAttribute());
        $this->assertSame($classMetadata, $component->getComponentClass());
    }

    public function testGetComponentAttribute(): void
    {
        $componentAttribute = new Component();
        $classMetadata = $this->createClassMetadata($this->TestClass());
        $component = new ComponentEntity($componentAttribute, $classMetadata);

        $this->assertSame($componentAttribute, $component->getComponentAttribute());
    }

    public function testGetComponentClass(): void
    {
        $componentAttribute = new Component();
        $classMetadata = $this->createClassMetadata($this->TestClass());
        $component = new ComponentEntity($componentAttribute, $classMetadata);

        $this->assertSame($classMetadata, $component->getComponentClass());
        $this->assertSame($this->TestClass(), $component->getComponentClass()->getName());
    }

    public function testComponentAttributeStorage(): void
    {
        $componentAttribute = new Service();
        $classMetadata = $this->createClassMetadata($this->TestClass());
        $component = new ComponentEntity($componentAttribute, $classMetadata);

        $this->assertInstanceOf(Service::class, $component->getComponentAttribute());
        $this->assertInstanceOf(Component::class, $component->getComponentAttribute());
    }

    public function testComponentClassReflection(): void
    {
        $componentAttribute = new Component();
        $classMetadata = $this->createClassMetadata(ComponentTest::class);
        $component = new ComponentEntity($componentAttribute, $classMetadata);

        $this->assertSame(ComponentTest::class, $component->getComponentClass()->getName());
    }

    private function TestClass(): string
    {
        return ComponentTest::class;
    }

    /**
     * 创建 ClassMetadata 实例用于测试.
     *
     * @param string $className 类名
     *
     * @return ClassMetadata
     */
    private function createClassMetadata(string $className): ClassMetadata
    {
        $reflection = new \ReflectionClass($className);

        return new ClassMetadata(
            $reflection->getName(),
            $reflection->getNamespaceName(),
            $reflection->getFileName() ?: 'unknown',
            $reflection->isInterface() ? 'interface' : ($reflection->isTrait() ? 'trait' : 'class'),
            $reflection->getParentClass()?->getName(),
            $reflection->getInterfaceNames(),
            $reflection->getTraitNames(),
            $reflection->isAbstract(),
            $reflection->isFinal(),
            method_exists($reflection, 'isReadOnly') ? $reflection->isReadOnly() : false
        );
    }
}
