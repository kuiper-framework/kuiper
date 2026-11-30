<?php

declare(strict_types=1);

namespace kuiper\reflection;

use kuiper\reflection\analysis\ClassMetadata;
use kuiper\reflection\ReflectionClassInterface;
use PHPUnit\Framework\TestCase;

class ReflectionClassInterfaceTest extends TestCase
{
    public function testClassMetadataImplementsInterface(): void
    {
        $metadata = $this->createClassMetadata();

        $this->assertInstanceOf(ReflectionClassInterface::class, $metadata);
    }

    public function testMethodNamesMatchReflectionClass(): void
    {
        $metadata = $this->createClassMetadata();

        // 测试新方法存在并可调用
        $this->assertSame('MyClass', $metadata->getName());
        $this->assertSame('My\Namespace', $metadata->getNamespaceName());
        $this->assertSame(['Interface1', 'Interface2'], $metadata->getInterfaceNames());
        $this->assertSame(['Trait1', 'Trait2'], $metadata->getTraitNames());

        // 测试向后兼容：旧方法仍可用
        $this->assertSame('MyClass', $metadata->getClassName());
        $this->assertSame('My\Namespace', $metadata->getNamespace());
        $this->assertSame(['Interface1', 'Interface2'], $metadata->getInterfaces());
        $this->assertSame(['Trait1', 'Trait2'], $metadata->getTraits());
    }

    public function testIsMethodsConsistentWithReflectionClass(): void
    {
        $metadata = new ClassMetadata(
            'MyClass',
            'My\Namespace',
            '/path/to/MyClass.php',
            'class',
            'ParentClass',
            ['Interface1'],
            ['Trait1'],
            true,  // abstract
            false, // final
            false  // readonly
        );

        $this->assertFalse($metadata->isInterface());
        $this->assertFalse($metadata->isTrait());
        $this->assertTrue($metadata->isAbstract());
        $this->assertFalse($metadata->isFinal());
        $this->assertFalse($metadata->isReadOnly());
    }

    public function testIsInterface(): void
    {
        $metadata = new ClassMetadata(
            'MyInterface',
            'My\Namespace',
            '/path/to/MyInterface.php',
            'interface'
        );

        $this->assertTrue($metadata->isInterface());
        $this->assertFalse($metadata->isTrait());
        $this->assertSame('interface', $metadata->getType());
    }

    public function testIsTrait(): void
    {
        $metadata = new ClassMetadata(
            'MyTrait',
            'My\Namespace',
            '/path/to/MyTrait.php',
            'trait'
        );

        $this->assertTrue($metadata->isTrait());
        $this->assertFalse($metadata->isInterface());
        $this->assertSame('trait', $metadata->getType());
    }

    public function testIsReadOnly(): void
    {
        $metadata = new ClassMetadata(
            'MyClass',
            'My\Namespace',
            '/path/to/MyClass.php',
            'class',
            null,
            [],
            [],
            false,
            false,
            true  // readonly
        );

        $this->assertTrue($metadata->isReadOnly());

        // 测试向后兼容：旧方法仍可用
        $this->assertTrue($metadata->isReadonly());
    }

    public function testGetParentClass(): void
    {
        $metadata = new ClassMetadata(
            'ChildClass',
            'My\Namespace',
            '/path/to/ChildClass.php',
            'class',
            'ParentClass'
        );

        $this->assertSame('ParentClass', $metadata->getParentClass());
    }

    public function testGetParentClassReturnsNullForNoParent(): void
    {
        $metadata = new ClassMetadata(
            'OrphanClass',
            'My\Namespace',
            '/path/to/OrphanClass.php'
        );

        $this->assertNull($metadata->getParentClass());
    }

    public function testGetFileName(): void
    {
        $metadata = new ClassMetadata(
            'MyClass',
            'My\Namespace',
            '/path/to/MyClass.php'
        );

        $this->assertSame('/path/to/MyClass.php', $metadata->getFileName());
    }

    public function testToArrayAndFromArrayRoundtrip(): void
    {
        $original = new ClassMetadata(
            'TestClass',
            'TestNamespace',
            '/path/to/TestClass.php',
            'class',
            'ParentClass',
            ['Interface1', 'Interface2'],
            ['Trait1'],
            true,  // abstract
            false, // final
            true   // readonly
        );

        $restored = ClassMetadata::fromArray($original->toArray());

        // 测试接口方法
        $this->assertSame($original->getName(), $restored->getName());
        $this->assertSame($original->getNamespaceName(), $restored->getNamespaceName());
        $this->assertSame($original->getFileName(), $restored->getFileName());
        $this->assertSame($original->isInterface(), $restored->isInterface());
        $this->assertSame($original->isTrait(), $restored->isTrait());
        $this->assertSame($original->isAbstract(), $restored->isAbstract());
        $this->assertSame($original->isFinal(), $restored->isFinal());
        $this->assertSame($original->isReadOnly(), $restored->isReadOnly());
        $this->assertSame($original->getParentClass(), $restored->getParentClass());
        $this->assertSame($original->getInterfaceNames(), $restored->getInterfaceNames());
        $this->assertSame($original->getTraitNames(), $restored->getTraitNames());

        // 测试向后兼容：旧方法仍可用
        $this->assertSame($original->getClassName(), $restored->getClassName());
        $this->assertSame($original->getNamespace(), $restored->getNamespace());
        $this->assertSame($original->getType(), $restored->getType());
        $this->assertSame($original->getInterfaces(), $restored->getInterfaces());
        $this->assertSame($original->getTraits(), $restored->getTraits());
        $this->assertSame($original->isReadonly(), $restored->isReadonly());
    }

    public function testToReflectionClass(): void
    {
        $metadata = new ClassMetadata(
            'stdClass',
            '',
            '/path/to/stdClass.php'
        );

        $reflectionClass = $metadata->toReflectionClass();

        $this->assertInstanceOf(\ReflectionClass::class, $reflectionClass);
        $this->assertSame('stdClass', $reflectionClass->getName());
    }

    public function testInterfaceMethodsReturnCorrectTypes(): void
    {
        $metadata = new ClassMetadata(
            'MyClass',
            'My\Namespace',
            '/path/to/MyClass.php',
            'class',
            'ParentClass',
            ['Interface1', 'Interface2'],
            ['Trait1', 'Trait2']
        );

        // 测试返回类型
        $this->assertIsString($metadata->getName());
        $this->assertIsString($metadata->getNamespaceName());
        $this->assertIsString($metadata->getFileName());
        $this->assertIsBool($metadata->isInterface());
        $this->assertIsBool($metadata->isTrait());
        $this->assertIsBool($metadata->isAbstract());
        $this->assertIsBool($metadata->isFinal());
        $this->assertIsBool($metadata->isReadOnly());
        $this->assertIsArray($metadata->getInterfaceNames());
        $this->assertIsArray($metadata->getTraitNames());
    }

    private function createClassMetadata(): ClassMetadata
    {
        return new ClassMetadata(
            'MyClass',
            'My\Namespace',
            '/path/to/MyClass.php',
            'class',
            'ParentClass',
            ['Interface1', 'Interface2'],
            ['Trait1', 'Trait2'],
            false,
            false,
            false
        );
    }
}
