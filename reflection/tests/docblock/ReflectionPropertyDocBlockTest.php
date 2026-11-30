<?php

declare(strict_types=1);

namespace kuiper\reflection\docblock;

use kuiper\reflection\ReflectionPropertyDocBlock;
use kuiper\reflection\ReflectionPropertyDocBlockInterface;
use kuiper\reflection\ReflectionType;
use PHPUnit\Framework\TestCase;

class ReflectionPropertyDocBlockTest extends TestCase
{
    private \ReflectionProperty $reflectionProperty;
    private ReflectionType $type;
    private ReflectionPropertyDocBlock $docBlock;

    protected function setUp(): void
    {
        // 创建一个测试类的反射属性
        $this->reflectionProperty = new \ReflectionProperty(self::class, 'docBlock');

        // 创建类型
        $this->type = ReflectionType::parse('string');

        // 创建 ReflectionPropertyDocBlock 实例
        $this->docBlock = new ReflectionPropertyDocBlock(
            $this->reflectionProperty,
            $this->type
        );
    }

    public function testGetProperty(): void
    {
        $property = $this->docBlock->getProperty();

        $this->assertSame($this->reflectionProperty, $property);
        $this->assertInstanceOf(\ReflectionProperty::class, $property);
    }

    public function testGetType(): void
    {
        $type = $this->docBlock->getType();

        $this->assertSame($this->type, $type);
        $this->assertInstanceOf(ReflectionType::class, $type);
    }

    public function testGetTypeName(): void
    {
        $type = $this->docBlock->getType();

        $this->assertEquals('string', $type->getName());
    }

    public function testGetTypeWithNull(): void
    {
        $nullableType = ReflectionType::parse('?string');

        $docBlock = new ReflectionPropertyDocBlock(
            $this->reflectionProperty,
            $nullableType
        );

        $type = $docBlock->getType();

        $this->assertTrue($type->allowsNull());
        $this->assertEquals('string', $type->getName()); // getName() 返回不含 ? 的类型名
    }

    public function testGetTypeWithClassType(): void
    {
        $classType = ReflectionType::parse('stdClass');

        $docBlock = new ReflectionPropertyDocBlock(
            $this->reflectionProperty,
            $classType
        );

        $type = $docBlock->getType();

        $this->assertEquals('stdClass', $type->getName());
        $this->assertTrue($type->isClass());
    }

    public function testGetTypeWithArrayType(): void
    {
        // Use array<int> notation which is properly parsed
        $arrayType = ReflectionType::parse('array<int>');

        $docBlock = new ReflectionPropertyDocBlock(
            $this->reflectionProperty,
            $arrayType
        );

        $type = $docBlock->getType();

        $this->assertEquals('int[]', $type->getName());
        $this->assertTrue($type->isArray());
    }

    public function testGetTypeWithUnionType(): void
    {
        $unionType = ReflectionType::parse('string|int');

        $docBlock = new ReflectionPropertyDocBlock(
            $this->reflectionProperty,
            $unionType
        );

        $type = $docBlock->getType();

        $this->assertEquals('string|int', $type->getName());
        $this->assertTrue($type->isComposite());
    }

    public function testConstructorWithReadOnlyProperties(): void
    {
        // 验证 getProperty() 方法是公开的
        $reflectionMethod = new \ReflectionMethod($this->docBlock, 'getProperty');

        $this->assertTrue($reflectionMethod->isPublic());

        // 验证 getType() 方法是公开的
        $reflectionMethod2 = new \ReflectionMethod($this->docBlock, 'getType');

        $this->assertTrue($reflectionMethod2->isPublic());
    }

    public function testImplementsInterface(): void
    {
        $this->assertInstanceOf(ReflectionPropertyDocBlockInterface::class, $this->docBlock);
    }
}
