<?php

declare(strict_types=1);

namespace kuiper\di\tests;

use DI\Definition\ObjectDefinition;
use DI\Definition\ObjectDefinition\MethodInjection;
use DI\Definition\Reference;
use kuiper\di\BeanAwareInjection;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class BeanAwareInjectionTest extends TestCase
{
    // 创建测试接口
    public static function setUpBeforeClass(): void
    {
        eval('namespace kuiper\\di\\tests; interface ValidAwareInterface { public function setService(TestServiceInterface $service): void; }');
        eval('namespace kuiper\\di\\tests; interface TestServiceInterface { }');
        eval('namespace kuiper\\di\\tests; interface MultipleMethodsInterface { public function setService(TestServiceInterface $service): void; public function setAnother(TestAnotherInterface $another): void; }');
        eval('namespace kuiper\\di\\tests; interface TestAnotherInterface { }');
        eval('namespace kuiper\\di\\tests; interface NoMethodsInterface { }');
        eval('namespace kuiper\\di\\tests; interface NoParametersInterface { public function setService(): void; }');
        eval('namespace kuiper\\di\\tests; interface UnionTypeInterface { public function setService(string|int $service): void; }');
        eval('namespace kuiper\\di\\tests; interface NoTypeInterface { public function setService($service): void; }');
        eval('namespace kuiper\\di\\tests; interface BuiltinTypeInterface { public function setService(string $service): void; }');
    }

    // 成功创建测试
    public function testCreateValidInterface(): void
    {
        $injection = BeanAwareInjection::create('kuiper\\di\\tests\\ValidAwareInterface');

        $this->assertSame('kuiper\\di\\tests\\ValidAwareInterface', $injection->getInterfaceName());
    }

    public function testGetInterfaceName(): void
    {
        $injection = BeanAwareInjection::create('kuiper\\di\\tests\\ValidAwareInterface');

        $this->assertSame('kuiper\\di\\tests\\ValidAwareInterface', $injection->getInterfaceName());
    }

    // 异常情况测试
    public function testCreateWithNonExistentInterface(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Interface NonExistentInterface does not exist');

        BeanAwareInjection::create('NonExistentInterface');
    }

    public function testCreateWithMultipleMethods(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('should have only 1 method(s)');

        BeanAwareInjection::create('kuiper\\di\\tests\\MultipleMethodsInterface');
    }

    public function testCreateWithNoMethods(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must have at least one public method');

        BeanAwareInjection::create('kuiper\\di\\tests\\NoMethodsInterface');
    }

    public function testCreateWithNoParameters(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must have at least one parameter');

        BeanAwareInjection::create('kuiper\\di\\tests\\NoParametersInterface');
    }

    public function testCreateWithUnionTypeParameter(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('has union type');

        BeanAwareInjection::create('kuiper\\di\\tests\\UnionTypeInterface');
    }

    public function testCreateWithNoTypeParameter(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must have a type hint');

        BeanAwareInjection::create('kuiper\\di\\tests\\NoTypeInterface');
    }

    public function testCreateWithBuiltinTypeParameter(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must be a class type');

        BeanAwareInjection::create('kuiper\\di\\tests\\BuiltinTypeInterface');
    }

    // match() 方法测试
    public function testMatchReturnsTrueForImplementingClass(): void
    {
        $injection = BeanAwareInjection::create('kuiper\\di\\tests\\ValidAwareInterface');

        $implementingClass = new class () implements \kuiper\di\tests\ValidAwareInterface {
            public function setService(\kuiper\di\tests\TestServiceInterface $service): void
            {
            }
        };

        $this->assertTrue($injection->match($implementingClass::class));
    }

    public function testMatchReturnsFalseForNonImplementingClass(): void
    {
        $injection = BeanAwareInjection::create('kuiper\\di\\tests\\ValidAwareInterface');

        $nonImplementingClass = new class () {
        };

        $this->assertFalse($injection->match($nonImplementingClass::class));
    }

    // inject() 方法测试
    public function testInjectAddsMethodInjection(): void
    {
        $injection = BeanAwareInjection::create('kuiper\\di\\tests\\ValidAwareInterface');
        $definition = $this->createMock(ObjectDefinition::class);
        $definition->expects($this->once())
            ->method('getMethodInjections')
            ->willReturn([]);
        $definition->expects($this->once())
            ->method('addMethodInjection')
            ->with($this->callback(function (MethodInjection $injection) {
                return 'setService' === $injection->getMethodName();
            }));

        $injection->inject($definition);
    }

    public function testInjectDoesNotDuplicateMethodInjection(): void
    {
        $injection = BeanAwareInjection::create('kuiper\\di\\tests\\ValidAwareInterface');
        $existingInjection = new MethodInjection('setService', []);

        $definition = $this->createMock(ObjectDefinition::class);
        $definition->expects($this->once())
            ->method('getMethodInjections')
            ->willReturn([$existingInjection]);
        $definition->expects($this->never())
            ->method('addMethodInjection');

        $injection->inject($definition);
    }

    // 私有方法测试（通过反射）
    public function testFormatUnionType(): void
    {
        // 创建一个包含 union type 的接口
        eval('namespace kuiper\\di\\tests; interface TestUnionTypeInterface { public function setService(string|int $service): void; }');

        $reflectionClass = new ReflectionClass('kuiper\\di\\tests\\TestUnionTypeInterface');
        $method = $reflectionClass->getMethod('setService');
        $parameter = $method->getParameters()[0];
        $type = $parameter->getType();

        $this->assertInstanceOf(\ReflectionUnionType::class, $type);

        // 通过反射调用私有方法测试
        $method = new \ReflectionMethod(BeanAwareInjection::class, 'formatUnionType');
        $method->setAccessible(true);
        $formatted = $method->invoke(null, $type);

        $this->assertStringContainsString('string', $formatted);
        $this->assertStringContainsString('int', $formatted);
    }

    // 工厂验证测试
    public function testCreateWithReflectionReturnsReference(): void
    {
        $injection = BeanAwareInjection::create('kuiper\\di\\tests\\ValidAwareInterface');

        $definition = $this->createMock(ObjectDefinition::class);
        $definition->expects($this->once())
            ->method('getMethodInjections')
            ->willReturn([]);

        $definition->expects($this->once())
            ->method('addMethodInjection')
            ->with($this->callback(function (MethodInjection $methodInjection) {
                $params = $methodInjection->getParameters();
                return 1 === count($params)
                    && $params[0] instanceof Reference
                    && 'kuiper\\di\\tests\\TestServiceInterface' === $params[0]->getTargetEntryName();
            }));

        $injection->inject($definition);
    }

    public function testCreateReturnsValidInjection(): void
    {
        $injection = BeanAwareInjection::create('kuiper\\di\\tests\\ValidAwareInterface');

        $this->assertSame('kuiper\\di\\tests\\ValidAwareInterface', $injection->getInterfaceName());
        $this->assertSame('setService', $this->getPrivateProperty($injection, 'setter'));
    }

    private function getPrivateProperty(object $object, string $property): mixed
    {
        $reflection = new \ReflectionClass($object);
        $property = $reflection->getProperty($property);
        $property->setAccessible(true);

        return $property->getValue($object);
    }
}
