<?php

declare(strict_types=1);

namespace kuiper\reflection\analysis;

use kuiper\reflection\analysis\ClassMetadata;
use PHPUnit\Framework\TestCase;

class ClassMetadataTest extends TestCase
{
    public function testConstructorWithDefaultValues(): void
    {
        $metadata = new ClassMetadata(
            'TestClass',
            'TestNamespace',
            '/path/to/TestClass.php'
        );

        $this->assertEquals('TestClass', $metadata->getClassName());
        $this->assertEquals('TestNamespace', $metadata->getNamespace());
        $this->assertEquals('/path/to/TestClass.php', $metadata->getFileName());
        $this->assertEquals('class', $metadata->getType());
        $this->assertNull($metadata->getParentClass());
        $this->assertEquals([], $metadata->getInterfaces());
        $this->assertEquals([], $metadata->getTraits());
        $this->assertFalse($metadata->isAbstract());
        $this->assertFalse($metadata->isFinal());
        $this->assertFalse($metadata->isReadonly());
    }

    public function testConstructorWithAllParameters(): void
    {
        $metadata = new ClassMetadata(
            'TestChildClass',
            'TestNamespace',
            '/path/to/TestChildClass.php',
            'class',
            'TestParentClass',
            ['Interface1', 'Interface2'],
            ['Trait1', 'Trait2'],
            true,
            false,
            false
        );

        $this->assertEquals('TestChildClass', $metadata->getClassName());
        $this->assertEquals('TestParentClass', $metadata->getParentClass());
        $this->assertEquals(['Interface1', 'Interface2'], $metadata->getInterfaces());
        $this->assertEquals(['Trait1', 'Trait2'], $metadata->getTraits());
        $this->assertTrue($metadata->isAbstract());
        $this->assertFalse($metadata->isFinal());
        $this->assertFalse($metadata->isReadonly());
    }

    public function testGetTypeForClass(): void
    {
        $metadata = new ClassMetadata('Test', 'Ns', '/path.php', 'class');
        $this->assertEquals('class', $metadata->getType());
    }

    public function testGetTypeForInterface(): void
    {
        $metadata = new ClassMetadata('TestInterface', 'Ns', '/path.php', 'interface');
        $this->assertEquals('interface', $metadata->getType());
    }

    public function testGetTypeForTrait(): void
    {
        $metadata = new ClassMetadata('TestTrait', 'Ns', '/path.php', 'trait');
        $this->assertEquals('trait', $metadata->getType());
    }

    public function testIsFinal(): void
    {
        $metadata = new ClassMetadata(
            'Test',
            'Ns',
            '/path.php',
            'class',
            null,
            [],
            [],
            false,
            true,
            false
        );

        $this->assertTrue($metadata->isFinal());
    }

    public function testIsReadonly(): void
    {
        $metadata = new ClassMetadata(
            'Test',
            'Ns',
            '/path.php',
            'class',
            null,
            [],
            [],
            false,
            false,
            true
        );

        $this->assertTrue($metadata->isReadonly());
    }

    public function testToArray(): void
    {
        $metadata = new ClassMetadata(
            'TestClass',
            'TestNamespace',
            '/path/to/TestClass.php',
            'class',
            'ParentClass',
            ['Interface1'],
            ['Trait1'],
            true,
            false,
            false
        );

        $expected = [
            'className' => 'TestClass',
            'namespace' => 'TestNamespace',
            'fileName' => '/path/to/TestClass.php',
            'type' => 'class',
            'parentClass' => 'ParentClass',
            'interfaces' => ['Interface1'],
            'traits' => ['Trait1'],
            'abstract' => true,
            'final' => false,
            'readonly' => false,
            'attributes' => [],
        ];

        $this->assertEquals($expected, $metadata->toArray());
    }

    public function testFromArray(): void
    {
        $data = [
            'className' => 'TestClass',
            'namespace' => 'TestNamespace',
            'fileName' => '/path/to/TestClass.php',
            'type' => 'interface',
            'parentClass' => null,
            'interfaces' => [],
            'traits' => [],
            'abstract' => false,
            'final' => true,
            'readonly' => false,
        ];

        $metadata = ClassMetadata::fromArray($data);

        $this->assertEquals('TestClass', $metadata->getClassName());
        $this->assertEquals('TestNamespace', $metadata->getNamespace());
        $this->assertEquals('/path/to/TestClass.php', $metadata->getFileName());
        $this->assertEquals('interface', $metadata->getType());
        $this->assertTrue($metadata->isFinal());
    }

    public function testFromArrayWithOptionalFieldsMissing(): void
    {
        $data = [
            'className' => 'TestClass',
            'namespace' => 'TestNamespace',
            'fileName' => '/path/to/TestClass.php',
            'type' => 'class',
        ];

        $metadata = ClassMetadata::fromArray($data);

        $this->assertNull($metadata->getParentClass());
        $this->assertEquals([], $metadata->getInterfaces());
        $this->assertEquals([], $metadata->getTraits());
        $this->assertFalse($metadata->isAbstract());
        $this->assertFalse($metadata->isFinal());
        $this->assertFalse($metadata->isReadonly());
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
            true,
            false,
            true
        );

        $restored = ClassMetadata::fromArray($original->toArray());

        $this->assertEquals($original->getClassName(), $restored->getClassName());
        $this->assertEquals($original->getNamespace(), $restored->getNamespace());
        $this->assertEquals($original->getFileName(), $restored->getFileName());
        $this->assertEquals($original->getType(), $restored->getType());
        $this->assertEquals($original->getParentClass(), $restored->getParentClass());
        $this->assertEquals($original->getInterfaces(), $restored->getInterfaces());
        $this->assertEquals($original->getTraits(), $restored->getTraits());
        $this->assertEquals($original->isAbstract(), $restored->isAbstract());
        $this->assertEquals($original->isFinal(), $restored->isFinal());
        $this->assertEquals($original->isReadonly(), $restored->isReadonly());
        $this->assertEquals($original->getAttributes(), $restored->getAttributes());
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
        $this->assertEquals('stdClass', $reflectionClass->getName());
    }

    public function testToReflectionClassLoadsClassFile(): void
    {
        // 创建临时类文件
        $tempFile = sys_get_temp_dir().'/TestDynamicClass_'.uniqid().'.php';
        $className = 'TestDynamicClass_'.uniqid();

        file_put_contents($tempFile, "<?php
class $className {
    public function testMethod() {
        return 'test';
    }
}
");

        $metadata = new ClassMetadata(
            $className,
            '',
            $tempFile
        );

        $reflectionClass = $metadata->toReflectionClass();

        $this->assertInstanceOf(\ReflectionClass::class, $reflectionClass);
        $this->assertEquals($className, $reflectionClass->getName());
        $this->assertTrue($reflectionClass->hasMethod('testMethod'));

        // 清理
        unlink($tempFile);
    }
}
