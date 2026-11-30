<?php

declare(strict_types=1);

namespace kuiper\integration\reflection;

use kuiper\reflection\ReflectionDocBlockFactory;
use kuiper\reflection\ReflectionType;
use kuiper\reflection\resolution\UseStatementCache;
use PHPUnit\Framework\TestCase;

/**
 * 验证反射模块文档中代码示例的集成测试.
 */
class IndexTest extends TestCase
{
    /**
     * 测试基本类型解析.
     */
    public function testBasicTypeParsing(): void
    {
        // 从类型字符串解析
        $type = ReflectionType::parse('string');
        $this->assertEquals('string', $type->getName());
        $this->assertTrue($type->isScalar());

        // 解析可空类型
        $type = ReflectionType::parse('?int');
        $this->assertTrue($type->allowsNull());

        // 解析联合类型
        $type = ReflectionType::parse('string|int');
        $this->assertTrue($type->isComposite());
    }

    /**
     * 测试从 PHP 反射创建类型.
     */
    public function testCreateFromPhpReflection(): void
    {
        $method = new \ReflectionMethod($this, 'exampleMethod');
        $parameter = $method->getParameters()[0];
        $type = ReflectionType::fromPhpType($parameter->getType());
        $this->assertStringContainsString('string', (string) $type);
        $this->assertStringContainsString('array', (string) $type);

        $returnType = ReflectionType::fromPhpType($method->getReturnType());
        $this->assertEquals('?int', (string) $returnType);
    }

    /**
     * 示例方法用于反射测试.
     */
    private function exampleMethod(string|array $data): ?int
    {
        return null;
    }

    /**
     * 测试类型检查.
     */
    public function testTypeChecking(): void
    {
        $type = ReflectionType::parse('string');

        $this->assertTrue($type->isScalar());
        $this->assertTrue($type->isPrimitive());
        $this->assertFalse($type->isArray());
        $this->assertFalse($type->isClass());

        // 值验证
        $this->assertTrue($type->isValid('hello'));
        $this->assertFalse($type->isValid(123));
    }

    /**
     * 测试类型比较.
     */
    public function testTypeComparison(): void
    {
        $type1 = ReflectionType::parse('string');
        $type2 = ReflectionType::parse('string');
        $type3 = ReflectionType::parse('?string');

        $this->assertTrue($type1->equals($type2));
        $this->assertFalse($type1->equals($type3));
    }

    /**
     * 测试缓存功能.
     */
    public function testCacheFunctionality(): void
    {
        $factory = new ReflectionDocBlockFactory(100, new UseStatementCache());
        $stats = $factory->getCacheStats();

        $this->assertEquals('lru', $stats['mode']);
        $this->assertEquals(100, $stats['max_size']);

        // 清除缓存
        $factory->clearCache();
        $this->assertTrue(true);
    }
}
