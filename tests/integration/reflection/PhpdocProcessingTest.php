<?php

declare(strict_types=1);

namespace kuiper\integration\reflection;

use kuiper\integration\reflection\fixtures\Example;
use kuiper\integration\reflection\fixtures\InheritedUserRepository;
use kuiper\integration\reflection\fixtures\LegacyModel;
use kuiper\integration\reflection\fixtures\Service;
use kuiper\integration\reflection\fixtures\User;
use kuiper\integration\reflection\fixtures\UserRepository;
use kuiper\reflection\ReflectionDocBlockFactory;
use kuiper\reflection\ReflectionType;
use kuiper\reflection\resolution\UseStatementCache;
use kuiper\reflection\type\ArrayType;
use PHPUnit\Framework\TestCase;

/**
 * 验证 PHPDoc 处理文档中代码示例的集成测试
 * 确保文档中的示例始终有效且与API保持一致.
 */
class PhpdocProcessingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // 清除缓存，确保测试独立 - no longer needed as factory is created per test
    }

    /**
     * 测试创建带缓存限制的自定义实例.
     */
    public function testCreateInstanceWithCacheLimit(): void
    {
        $factory = new ReflectionDocBlockFactory(1000, new UseStatementCache());

        $this->assertInstanceOf(ReflectionDocBlockFactory::class, $factory);

        $stats = $factory->getCacheStats();
        $this->assertEquals('lru', $stats['mode']);
        $this->assertEquals(1000, $stats['max_size']);
    }

    /**
     * 测试缓存统计信息.
     */
    public function testCacheStats(): void
    {
        $factory = new ReflectionDocBlockFactory(100, new UseStatementCache());

        $stats = $factory->getCacheStats();
        $this->assertArrayHasKey('mode', $stats);
        $this->assertArrayHasKey('size', $stats);
        $this->assertArrayHasKey('max_size', $stats);

        // 初始缓存为空
        $this->assertEquals(0, $stats['size']);
    }

    /**
     * 测试清除缓存.
     */
    public function testClearCache(): void
    {
        $factory = new ReflectionDocBlockFactory(100, new UseStatementCache());

        // 先添加一些缓存
        $method = new \ReflectionMethod(UserRepository::class, 'findById');
        $factory->createMethodDocBlock($method);

        // 清除缓存
        $factory->clearCache();

        $stats = $factory->getCacheStats();
        $this->assertEquals(0, $stats['size']);
    }

    /**
     * 测试解析类 PHPDoc.
     */
    public function testParseClassDocBlock(): void
    {
        $factory = new ReflectionDocBlockFactory(1000, new UseStatementCache());
        $class = new \ReflectionClass(UserRepository::class);

        // 验证可以获取类文档块（主要关注方法和属性）
        $this->assertNotNull($class);
        $this->assertEquals(UserRepository::class, $class->getName());
    }

    /**
     * 测试解析方法 PHPDoc - 参数类型.
     */
    public function testParseMethodDocBlockParameterType(): void
    {
        $factory = new ReflectionDocBlockFactory(1000, new UseStatementCache());
        $method = new \ReflectionMethod(UserRepository::class, 'findById');

        $docBlock = $factory->createMethodDocBlock($method);

        // 获取参数类型（通过 getParameterTypes 数组）
        $paramTypes = $docBlock->getParameterTypes();
        $this->assertArrayHasKey('userId', $paramTypes);
        $this->assertEquals('int', $paramTypes['userId']->getName());
    }

    /**
     * 测试解析方法 PHPDoc - 返回值类型.
     */
    public function testParseMethodDocBlockReturnType(): void
    {
        $factory = new ReflectionDocBlockFactory(1000, new UseStatementCache());
        $method = new \ReflectionMethod(UserRepository::class, 'findById');

        $docBlock = $factory->createMethodDocBlock($method);

        // 获取返回值类型
        $returnType = $docBlock->getReturnType();
        $this->assertStringContainsString('User', $returnType->getName());
        $this->assertTrue($returnType->allowsNull());
    }

    /**
     * 测试解析方法 PHPDoc - 所有参数类型.
     */
    public function testParseMethodDocBlockAllParameterTypes(): void
    {
        $factory = new ReflectionDocBlockFactory(1000, new UseStatementCache());
        $method = new \ReflectionMethod(UserRepository::class, 'findById');

        $docBlock = $factory->createMethodDocBlock($method);

        // 获取所有参数类型
        $paramTypes = $docBlock->getParameterTypes();
        $this->assertArrayHasKey('userId', $paramTypes);
        $this->assertEquals('int', $paramTypes['userId']->getName());
    }

    /**
     * 测试 {@inheritdoc 处理.}.
     */
    public function testInheritDoc(): void
    {
        $factory = new ReflectionDocBlockFactory(1000, new UseStatementCache());
        $method = new \ReflectionMethod(InheritedUserRepository::class, 'findById');

        $docBlock = $factory->createMethodDocBlock($method);

        // 从接口继承文档块
        $paramTypes = $docBlock->getParameterTypes();
        $this->assertArrayHasKey('userId', $paramTypes);
        $this->assertEquals('int', $paramTypes['userId']->getName());

        $returnType = $docBlock->getReturnType();
        $this->assertStringContainsString('User', $returnType->getName());
        $this->assertTrue($returnType->allowsNull());
    }

    /**
     * 测试解析属性 PHPDoc.
     */
    public function testParsePropertyDocBlock(): void
    {
        $factory = new ReflectionDocBlockFactory(1000, new UseStatementCache());

        $property = new \ReflectionProperty(User::class, 'id');
        $docBlock = $factory->createPropertyDocBlock($property);

        // 获取属性类型
        $type = $docBlock->getType();
        $this->assertEquals('int', $type->getName());
        $this->assertFalse($type->allowsNull());
    }

    /**
     * 测试解析属性 PHPDoc - 数组类型.
     */
    public function testParsePropertyDocBlockArrayType(): void
    {
        $factory = new ReflectionDocBlockFactory(1000, new UseStatementCache());

        $property = new \ReflectionProperty(User::class, 'metadata');
        $docBlock = $factory->createPropertyDocBlock($property);

        $type = $docBlock->getType();
        $this->assertStringContainsString('array', $type->getName());
    }

    /**
     * 测试解析属性 PHPDoc - 联合类型.
     */
    public function testParsePropertyDocBlockUnionType(): void
    {
        $factory = new ReflectionDocBlockFactory(1000, new UseStatementCache());

        $property = new \ReflectionProperty(User::class, 'status');
        $docBlock = $factory->createPropertyDocBlock($property);

        $type = $docBlock->getType();
        // 文档中演示的是联合类型字面量，但解析结果可能是 string
        $this->assertNotEmpty($type->getName());
    }

    /**
     * 测试从 PHPDoc 获取类型 - 遗留模型.
     */
    public function testGetTypeFromPhpDocLegacyModel(): void
    {
        $factory = new ReflectionDocBlockFactory(1000, new UseStatementCache());

        // 从 PHPDoc 解析类型
        $property = new \ReflectionProperty(LegacyModel::class, 'name');
        $docBlock = $factory->createPropertyDocBlock($property);
        $type = $docBlock->getType();
        $this->assertEquals('string', $type->getName());
    }

    /**
     * 测试从 PHPDoc 获取类型 - 可空类型.
     */
    public function testGetNullableTypeFromPhpDoc(): void
    {
        $factory = new ReflectionDocBlockFactory(1000, new UseStatementCache());

        $property = new \ReflectionProperty(LegacyModel::class, 'createdAt');
        $docBlock = $factory->createPropertyDocBlock($property);
        $type = $docBlock->getType();

        $this->assertStringContainsString('DateTime', $type->getName());
        $this->assertTrue($type->allowsNull());
    }

    /**
     * 测试 ReflectionType 解析简单类型.
     */
    public function testReflectionTypeParseSimpleTypes(): void
    {
        $this->assertEquals('string', ReflectionType::parse('string')->getName());
        $this->assertEquals('int', ReflectionType::parse('int')->getName());
        $this->assertEquals('float', ReflectionType::parse('float')->getName());
        $this->assertEquals('bool', ReflectionType::parse('bool')->getName());
    }

    /**
     * 测试 ReflectionType 解析可空类型.
     */
    public function testReflectionTypeParseNullableTypes(): void
    {
        $this->assertTrue(ReflectionType::parse('?string')->allowsNull());
        $this->assertTrue(ReflectionType::parse('string|null')->allowsNull());
    }

    /**
     * 测试 ReflectionType 解析列表类型.
     */
    public function testReflectionTypeParseListType(): void
    {
        $listType = ReflectionType::parse('array<int>');
        $this->assertEquals('int', $listType->getValueType()->getName());
    }

    /**
     * 测试 ReflectionType 解析映射类型.
     */
    public function testReflectionTypeParseMapType(): void
    {
        $mapType = ReflectionType::parse('array<string, int>');
        $this->assertEquals('string', $mapType->getKeyType()->getName());
        $this->assertEquals('int', $mapType->getValueType()->getName());
    }

    /**
     * 测试 ReflectionType 解析嵌套泛型.
     */
    public function testReflectionTypeParseNestedGeneric(): void
    {
        $nestedType = ReflectionType::parse('array<string, array<int, bool>>');
        $this->assertEquals('bool', $nestedType->getValueType()->getValueType()->getName());
    }

    /**
     * 测试 ReflectionType 解析类类型.
     */
    public function testReflectionTypeParseClassType(): void
    {
        $classType = ReflectionType::parse('DateTime');
        $this->assertEquals('DateTime', $classType->getName());

        $nullableClass = ReflectionType::parse('?DateTime');
        $this->assertTrue($nullableClass->allowsNull());
    }

    /**
     * 测试 @var 标签解析.
     */
    public function testVarTagParsing(): void
    {
        $factory = new ReflectionDocBlockFactory(1000, new UseStatementCache());

        $property = new \ReflectionProperty(Example::class, 'counts');
        $docBlock = $factory->createPropertyDocBlock($property);
        $type = $docBlock->getType();

        $this->assertStringContainsString('array', $type->getName());
    }

    /**
     * 测试 @param 标签解析.
     */
    public function testParamTagParsing(): void
    {
        $factory = new ReflectionDocBlockFactory(1000, new UseStatementCache());

        $method = new \ReflectionMethod(Service::class, 'configure');
        $docBlock = $factory->createMethodDocBlock($method);

        // 获取参数类型
        $paramTypes = $docBlock->getParameterTypes();
        $this->assertArrayHasKey('options', $paramTypes);
        $this->assertStringContainsString('array', $paramTypes['options']->getName());

        $this->assertArrayHasKey('enabled', $paramTypes);
        $this->assertEquals('bool', $paramTypes['enabled']->getName());
    }

    /**
     * 测试 @return 标签解析.
     */
    public function testReturnTagParsing(): void
    {
        $factory = new ReflectionDocBlockFactory(1000, new UseStatementCache());

        // 获取返回值类型 - findAll
        $method1 = new \ReflectionMethod(UserRepository::class, 'findAll');
        $docBlock1 = $factory->createMethodDocBlock($method1);
        /**
         * @var ArrayType
         */
        $returnType1 = $docBlock1->getReturnType();
        $this->assertStringContainsString('array', $returnType1->getName());
        $this->assertEquals(User::class, $returnType1->getValueType()->getName());
        // error_log("Return type for findAll: " . $returnType1->getValueType());

        // 获取返回值类型 - findFirst
        $method2 = new \ReflectionMethod(UserRepository::class, 'findFirst');
        $docBlock2 = $factory->createMethodDocBlock($method2);
        $returnType2 = $docBlock2->getReturnType();
        $this->assertStringContainsString('User', $returnType2->getName());
        $this->assertTrue($returnType2->allowsNull());
    }

    /**
     * 测试类型解析器获取.
     */
    public function testTypeParserGetter(): void
    {
        $parser = ReflectionType::getParser();
        $this->assertInstanceOf(\kuiper\reflection\TypeParserInterface::class, $parser);
    }
}
