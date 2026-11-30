<?php

declare(strict_types=1);

namespace kuiper\di\tests;

use kuiper\di\attribute\Component as ComponentAttribute;
use kuiper\di\attribute\Service;
use kuiper\di\Component;
use kuiper\di\ComponentCollection;
use kuiper\reflection\analysis\ClassMetadata;
use PHPUnit\Framework\TestCase;

class ComponentCollectionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ComponentCollection::clearInstance();
    }

    protected function tearDown(): void
    {
        ComponentCollection::clearInstance();
        parent::tearDown();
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

    // 单例模式测试
    public function testGetInstanceReturnsSameInstance(): void
    {
        $instance1 = ComponentCollection::getInstance();
        $instance2 = ComponentCollection::getInstance();

        $this->assertSame($instance1, $instance2);
    }

    public function testClearInstanceResetsSingleton(): void
    {
        $instance1 = ComponentCollection::getInstance();
        ComponentCollection::clearInstance();
        $instance2 = ComponentCollection::getInstance();

        $this->assertNotSame($instance1, $instance2);
    }

    // 组件注册测试
    public function testAddComponent(): void
    {
        $collection = ComponentCollection::getInstance();
        $attribute = new ComponentAttribute();
        $reflectionClass = $this->createClassMetadata(self::class);
        $component = new Component($attribute, $reflectionClass);

        $collection->addComponent($component);

        $this->assertTrue($collection->hasComponents());
    }

    public function testAddMultipleComponents(): void
    {
        $collection = ComponentCollection::getInstance();

        $component1 = new Component(
            new ComponentAttribute(),
            $this->createClassMetadata(self::class)
        );
        $collection->addComponent($component1);

        $component2 = new Component(
            new Service(),
            $this->createClassMetadata(TestCase::class)
        );
        $collection->addComponent($component2);

        $this->assertCount(1, $collection->getComponents(ComponentAttribute::class));
        $this->assertCount(1, $collection->getComponents(Service::class));
    }

    public function testAddComponentClearsInstanceOfCache(): void
    {
        $collection = ComponentCollection::getInstance();
        $component = new Component(
            new ComponentAttribute(),
            $this->createClassMetadata(self::class)
        );

        // 触发缓存
        $collection->getComponents(ComponentAttribute::class, \ReflectionAttribute::IS_INSTANCEOF);
        $collection->addComponent($component);

        // 验证缓存已清除（重新计算）
        $this->assertCount(1, $collection->getComponents(ComponentAttribute::class, \ReflectionAttribute::IS_INSTANCEOF));
    }

    // 组件获取测试
    public function testGetComponentsWithEmptyCollection(): void
    {
        $collection = ComponentCollection::getInstance();

        $this->assertEmpty($collection->getComponents(ComponentAttribute::class));
    }

    public function testGetComponentsReturnsRegisteredComponents(): void
    {
        $collection = ComponentCollection::getInstance();
        $component = new Component(
            new ComponentAttribute(),
            $this->createClassMetadata(self::class)
        );
        $collection->addComponent($component);

        $components = $collection->getComponents(ComponentAttribute::class);

        $this->assertCount(1, $components);
        $this->assertSame($component, $components[0]);
    }

    public function testGetComponentsWithDifferentAttributeClasses(): void
    {
        $collection = ComponentCollection::getInstance();

        $component1 = new Component(
            new ComponentAttribute(),
            $this->createClassMetadata(self::class)
        );
        $collection->addComponent($component1);

        $component2 = new Component(
            new Service(),
            $this->createClassMetadata(TestCase::class)
        );
        $collection->addComponent($component2);

        $this->assertCount(1, $collection->getComponents(ComponentAttribute::class));
        $this->assertCount(1, $collection->getComponents(Service::class));
    }

    public function testGetComponentsWithInstanceOfFlag(): void
    {
        $collection = ComponentCollection::getInstance();

        $component1 = new Component(
            new ComponentAttribute(),
            $this->createClassMetadata(self::class)
        );
        $collection->addComponent($component1);

        $component2 = new Component(
            new Service(),
            $this->createClassMetadata(TestCase::class)
        );
        $collection->addComponent($component2);

        // Service 继承自 ComponentAttribute，所以 instanceof ComponentAttribute 应该返回 2 个
        $components = $collection->getComponents(ComponentAttribute::class, \ReflectionAttribute::IS_INSTANCEOF);

        $this->assertCount(2, $components);
    }

    // 清除操作测试
    public function testClearAllComponents(): void
    {
        $collection = ComponentCollection::getInstance();

        $component1 = new Component(
            new ComponentAttribute(),
            $this->createClassMetadata(self::class)
        );
        $collection->addComponent($component1);

        $component2 = new Component(
            new Service(),
            $this->createClassMetadata(TestCase::class)
        );
        $collection->addComponent($component2);

        $collection->clearComponents();

        $this->assertFalse($collection->hasComponents());
        $this->assertEmpty($collection->getComponents(ComponentAttribute::class));
        $this->assertEmpty($collection->getComponents(Service::class));
    }

    public function testClearSpecificAttributeClass(): void
    {
        $collection = ComponentCollection::getInstance();

        $component1 = new Component(
            new ComponentAttribute(),
            $this->createClassMetadata(self::class)
        );
        $collection->addComponent($component1);

        $component2 = new Component(
            new Service(),
            $this->createClassMetadata(TestCase::class)
        );
        $collection->addComponent($component2);

        $collection->clearComponents(ComponentAttribute::class);

        $this->assertEmpty($collection->getComponents(ComponentAttribute::class));
        $this->assertCount(1, $collection->getComponents(Service::class));
    }

    public function testClearClearsInstanceOfCache(): void
    {
        $collection = ComponentCollection::getInstance();
        $component = new Component(
            new Service(),
            $this->createClassMetadata(TestCase::class)
        );
        $collection->addComponent($component);

        // 触发缓存
        $collection->getComponents(ComponentAttribute::class, \ReflectionAttribute::IS_INSTANCEOF);
        $collection->clearComponents();

        // 缓存应该已清除
        $this->assertEmpty($collection->getComponents(ComponentAttribute::class, \ReflectionAttribute::IS_INSTANCEOF));
    }

    // 状态检查测试
    public function testHasComponents(): void
    {
        $collection = ComponentCollection::getInstance();

        $this->assertFalse($collection->hasComponents());

        $component = new Component(
            new ComponentAttribute(),
            $this->createClassMetadata(self::class)
        );
        $collection->addComponent($component);

        $this->assertTrue($collection->hasComponents());
    }

    public function testHasComponentsOf(): void
    {
        $collection = ComponentCollection::getInstance();

        $this->assertFalse($collection->hasComponentsOf(ComponentAttribute::class));

        $component = new Component(
            new ComponentAttribute(),
            $this->createClassMetadata(self::class)
        );
        $collection->addComponent($component);

        $this->assertTrue($collection->hasComponentsOf(ComponentAttribute::class));
        $this->assertFalse($collection->hasComponentsOf(Service::class));
    }

    public function testHasComponentsOfWithInstanceOfFlag(): void
    {
        $collection = ComponentCollection::getInstance();

        $component = new Component(
            new Service(),
            $this->createClassMetadata(TestCase::class)
        );
        $collection->addComponent($component);

        $this->assertTrue($collection->hasComponentsOf(Service::class));
        $this->assertTrue($collection->hasComponentsOf(ComponentAttribute::class, \ReflectionAttribute::IS_INSTANCEOF));
        $this->assertFalse($collection->hasComponentsOf(ComponentAttribute::class, 0));
    }

    // 静态方法测试
    public function testStaticClear(): void
    {
        $collection = ComponentCollection::getInstance();
        $component = new Component(
            new ComponentAttribute(),
            $this->createClassMetadata(self::class)
        );
        $collection->addComponent($component);

        ComponentCollection::clear();

        $this->assertFalse($collection->hasComponents());
    }

    public function testStaticRegister(): void
    {
        $component = new Component(
            new ComponentAttribute(),
            $this->createClassMetadata(self::class)
        );

        ComponentCollection::register($component);

        $this->assertTrue(ComponentCollection::getInstance()->hasComponents());
    }

    public function testStaticGetComponents(): void
    {
        $component = new Component(
            new ComponentAttribute(),
            $this->createClassMetadata(self::class)
        );

        ComponentCollection::register($component);

        $components = ComponentCollection::getComponents(ComponentAttribute::class);

        $this->assertCount(1, $components);
        $this->assertSame($component, $components[0]);
    }
}
