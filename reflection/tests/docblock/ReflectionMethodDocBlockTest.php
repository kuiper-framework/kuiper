<?php

declare(strict_types=1);

namespace kuiper\reflection\docblock;

use kuiper\reflection\ReflectionMethodDocBlock;
use kuiper\reflection\ReflectionMethodDocBlockInterface;
use kuiper\reflection\ReflectionType;
use PHPUnit\Framework\TestCase;

class ReflectionMethodDocBlockTest extends TestCase
{
    private \ReflectionMethod $reflectionMethod;
    private array $parameterTypes;
    private ReflectionType $returnType;
    private ReflectionMethodDocBlock $docBlock;

    protected function setUp(): void
    {
        // 创建一个测试类的反射方法
        $this->reflectionMethod = new \ReflectionMethod(self::class, 'setUp');

        // 创建参数类型数组
        $this->parameterTypes = [
            'stringParam' => ReflectionType::parse('string'),
            'intParam' => ReflectionType::parse('int'),
        ];

        // 创建返回类型
        $this->returnType = ReflectionType::parse('void');

        // 创建 ReflectionMethodDocBlock 实例
        $this->docBlock = new ReflectionMethodDocBlock(
            $this->reflectionMethod,
            $this->parameterTypes,
            $this->returnType
        );
    }

    public function testGetMethod(): void
    {
        $method = $this->docBlock->getMethod();

        $this->assertSame($this->reflectionMethod, $method);
        $this->assertInstanceOf(\ReflectionMethod::class, $method);
    }

    public function testGetParameterTypes(): void
    {
        $parameterTypes = $this->docBlock->getParameterTypes();

        $this->assertIsArray($parameterTypes);
        $this->assertCount(2, $parameterTypes);
        $this->assertArrayHasKey('stringParam', $parameterTypes);
        $this->assertArrayHasKey('intParam', $parameterTypes);
    }

    public function testGetParameterTypesEmpty(): void
    {
        $docBlock = new ReflectionMethodDocBlock(
            $this->reflectionMethod,
            [],
            $this->returnType
        );

        $parameterTypes = $docBlock->getParameterTypes();

        $this->assertIsArray($parameterTypes);
        $this->assertCount(0, $parameterTypes);
    }

    public function testGetReturnType(): void
    {
        $returnType = $this->docBlock->getReturnType();

        $this->assertSame($this->returnType, $returnType);
        $this->assertInstanceOf(ReflectionType::class, $returnType);
    }

    public function testGetReturnTypeUnknown(): void
    {
        // ReflectionType 会将 'unknown' 解析为一个类类型
        $unknownType = ReflectionType::parse('mixed'); // mixed 更适合表示未知类型

        $docBlock = new ReflectionMethodDocBlock(
            $this->reflectionMethod,
            [],
            $unknownType
        );

        $returnType = $docBlock->getReturnType();

        $this->assertSame($unknownType, $returnType);
        $this->assertEquals('mixed', $returnType->getName());
    }

    public function testConstructorWithReadOnlyProperties(): void
    {
        $reflectionMethod = new \ReflectionMethod($this->docBlock, 'getMethod');

        $this->assertTrue($reflectionMethod->isPublic());
    }

    public function testImplementsInterface(): void
    {
        $this->assertInstanceOf(ReflectionMethodDocBlockInterface::class, $this->docBlock);
    }

    public function testParameterTypeInstance(): void
    {
        $parameterTypes = $this->docBlock->getParameterTypes();

        $this->assertInstanceOf(ReflectionType::class, $parameterTypes['stringParam']);
        $this->assertInstanceOf(ReflectionType::class, $parameterTypes['intParam']);
    }

    public function testParameterTypeName(): void
    {
        $parameterTypes = $this->docBlock->getParameterTypes();

        $this->assertEquals('string', $parameterTypes['stringParam']->getName());
        $this->assertEquals('int', $parameterTypes['intParam']->getName());
    }

    public function testReturnTypeName(): void
    {
        $returnType = $this->docBlock->getReturnType();

        $this->assertEquals('void', $returnType->getName());
    }
}
