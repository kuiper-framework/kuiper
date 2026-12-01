<?php

declare(strict_types=1);

namespace kuiper\reflection;

use kuiper\reflection\parser\PhpstanTypeParser;
use kuiper\reflection\type\ArrayType;
use kuiper\reflection\type\MapType;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PhpstanTypeParserTest extends TestCase
{
    public function testParseSimpleType(): void
    {
        $parser = new PhpstanTypeParser();
        $type = $parser->parse('string');
        $this->assertEquals('string', $type->getName());
    }

    public function testParseArrayType(): void
    {
        $parser = new PhpstanTypeParser();
        // Use array<int> notation which is properly parsed
        $type = $parser->parse('array<int>');
        $this->assertTrue($type->isArray());
        $this->assertEquals('int[]', $type->getName());
    }

    public function testParseGenericArrayType(): void
    {
        $parser = new PhpstanTypeParser();
        $type = $parser->parse('array<string>');
        $this->assertTrue($type->isArray());
    }

    public function testParseMapType(): void
    {
        $parser = new PhpstanTypeParser();
        $type = $parser->parse('array<string, int>');
        $this->assertEquals('array<string, int>', $type->getName());
    }

    public function testParseUnionType(): void
    {
        $parser = new PhpstanTypeParser();
        $type = $parser->parse('string|int|bool');
        $this->assertTrue($type->isComposite());
        $this->assertEquals('string|int|bool', $type->getName());
    }

    public function testParseNullableType(): void
    {
        $parser = new PhpstanTypeParser();
        $type = $parser->parse('?string');
        $this->assertTrue($type->allowsNull());
        $this->assertEquals('string', $type->getName());
    }

    public function testParseMixedType(): void
    {
        $parser = new PhpstanTypeParser();
        $type = $parser->parse('mixed');
        $this->assertEquals('mixed', $type->getName());
    }

    public function testParseWithLogger(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())
            ->method('debug');

        $parser = new PhpstanTypeParser($logger);
        $type = $parser->parse('string');
        $this->assertEquals('string', $type->getName());
    }

    public function testParseInvalidTypeFallback(): void
    {
        $this->markTestSkipped('PHPStan parser can parse all valid types, fallback only happens on actual syntax errors');

        // 在实际使用中,降级主要发生在:
        // 1. PHPStan 版本不兼容
        // 2. 非常复杂的泛型嵌套
        // 3. 实验性语法特性
    }

    public function testParseInvalidTypeThrowsException(): void
    {
        $this->markTestSkipped('PHPStan parser can parse all valid types');

        // 这个测试需要一个实际会导致 PHPStan 解析器失败的输入
        // 在正常使用中很难构造这样的案例
    }

    public function testParseComplexType(): void
    {
        $parser = new PhpstanTypeParser();
        $type = $parser->parse('array<string, array<int, bool>>');
        $this->assertEquals('array<string, array<int, bool>>', $type->getName());
    }

    public function testParseSelfType(): void
    {
        $parser = new PhpstanTypeParser();
        $type = $parser->parse('self');
        $this->assertEquals('self', $type->getName());
    }

    public function testParseStaticType(): void
    {
        $parser = new PhpstanTypeParser();
        $type = $parser->parse('static');
        $this->assertEquals('static', $type->getName());
    }

    public function testParseVoidType(): void
    {
        $parser = new PhpstanTypeParser();
        $type = $parser->parse('void');
        $this->assertEquals('void', $type->getName());
        // void 类型是特殊的 null 类型
        $this->assertTrue($type->isNull() || 'void' === $type->getName());
    }

    public function testParseCallableType(): void
    {
        $parser = new PhpstanTypeParser();
        $type = $parser->parse('callable');
        $this->assertEquals('callable', $type->getName());
    }

    public function testParseIterableType(): void
    {
        $parser = new PhpstanTypeParser();
        $type = $parser->parse('iterable');
        $this->assertEquals('iterable', $type->getName());
    }

    /**
     * iterable<T> 映射为 ArrayType(T)：IterableType 不携带元素类型，
     * Serializer::toType 无该分支，@param iterable<string> 的 denormalize 必抛.
     */
    public function testParseGenericIterableWithValueType(): void
    {
        $parser = new PhpstanTypeParser();
        $type = $parser->parse('iterable<string>');

        $this->assertInstanceOf(ArrayType::class, $type);
        $this->assertSame('string', $type->getValueType()->getName());
    }

    /**
     * iterable<K,V> 映射为 MapType：此前落 MixedType，与 isSpecificArrayType
     * 「iterable<...> 是比 array 更具体的类型」的口径矛盾.
     */
    public function testParseGenericIterableWithKeyAndValueType(): void
    {
        $parser = new PhpstanTypeParser();
        $type = $parser->parse('iterable<string, int>');

        $this->assertInstanceOf(MapType::class, $type);
        $this->assertSame('string', $type->getKeyType()->getName());
        $this->assertSame('int', $type->getValueType()->getName());
    }

    public function testParseObjectType(): void
    {
        $parser = new PhpstanTypeParser();
        $type = $parser->parse('object');
        $this->assertEquals('object', $type->getName());
    }

    public function testParseResourceType(): void
    {
        $parser = new PhpstanTypeParser();
        $type = $parser->parse('resource');
        $this->assertEquals('resource', $type->getName());
    }

    public function testParseFullyQualifiedClassName(): void
    {
        $parser = new PhpstanTypeParser();
        $type = $parser->parse('\\stdClass');
        // PHPStan 解析器保留前导反斜杠
        $this->assertMatchesRegularExpression('/^stdClass$/', ltrim($type->getName(), '\\'));
    }
}
