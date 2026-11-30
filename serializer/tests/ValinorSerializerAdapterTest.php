<?php

declare(strict_types=1);

namespace kuiper\serializer;

use CuyZ\Valinor\MapperBuilder;
use CuyZ\Valinor\NormalizerBuilder;
use kuiper\serializer\adapter\ValinorSerializerAdapter;
use kuiper\serializer\fixtures\TestDateTimeObject;
use kuiper\serializer\fixtures\TestNestedChild;
use kuiper\serializer\fixtures\TestNestedObject;
use kuiper\serializer\fixtures\TestValinorObject;
use PHPUnit\Framework\TestCase;
use Composer\Autoload\ClassLoader;
use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;

/**
 * ValinorSerializerAdapter 单元测试
 */
class ValinorSerializerAdapterTest extends TestCase
{
    private ValinorSerializerAdapter $serializer;

    protected function setUp(): void
    {
        $classLoader = new ClassLoader();
        $builder = new ContainerBuilder($classLoader, Config::create());
        $builder->addConfiguration(new SerializerConfiguration());
        $container = $builder->build();
        $this->serializer = $container->get(ValinorSerializerAdapter::class);
    }

    public function testToJsonWithString(): void
    {
        $result = $this->serializer->toJson('hello');
        $this->assertEquals('"hello"', $result);
    }

    public function testToJsonWithNumber(): void
    {
        $result = $this->serializer->toJson(123);
        $this->assertEquals('123', $result);
    }

    public function testToJsonWithBoolean(): void
    {
        $result = $this->serializer->toJson(true);
        $this->assertEquals('true', $result);
    }

    public function testToJsonWithArray(): void
    {
        $data = ['name' => 'test', 'value' => 123];
        $result = $this->serializer->toJson($data);
        $this->assertJson($result);
        $this->assertEquals($data, json_decode($result, true));
    }

    public function testToJsonWithObject(): void
    {
        // 使用 Valinor NormalizerBuilder 的 Format::array() 可以正常 normalize 对象
        $data = new TestValinorObject('test', 123);
        $result = $this->serializer->toJson($data);
        $this->assertJson($result);
        $decoded = json_decode($result, true);
        $this->assertEquals('test', $decoded['name']);
        $this->assertEquals(123, $decoded['value']);
    }

    public function testFromJsonWithString(): void
    {
        $result = $this->serializer->fromJson('"hello"', 'string');
        $this->assertEquals('hello', $result);
    }

    public function testFromJsonWithInt(): void
    {
        $result = $this->serializer->fromJson('123', 'int');
        $this->assertEquals(123, $result);
    }

    public function testFromJsonWithFloat(): void
    {
        $result = $this->serializer->fromJson('123.45', 'float');
        $this->assertEquals(123.45, $result);
    }

    public function testFromJsonWithBool(): void
    {
        $result = $this->serializer->fromJson('true', 'bool');
        $this->assertTrue($result);
    }

    public function testFromJsonWithArray(): void
    {
        $result = $this->serializer->fromJson('["a", "b", "c"]', 'array');
        $this->assertEquals(['a', 'b', 'c'], $result);
    }

    public function testFromJsonWithAssociativeArray(): void
    {
        $result = $this->serializer->fromJson('{"name": "test", "value": 123}', 'array');
        $this->assertEquals(['name' => 'test', 'value' => 123], $result);
    }

    public function testFromJsonWithClass(): void
    {
        $json = '{"name": "test", "value": 123}';
        $result = $this->serializer->fromJson($json, TestValinorObject::class);
        $this->assertInstanceOf(TestValinorObject::class, $result);
        $this->assertEquals('test', $result->name);
        $this->assertEquals(123, $result->value);
    }

    public function testFromJsonWithNestedObject(): void
    {
        $json = '{"name": "test", "nested": {"foo": "bar"}}';
        $result = $this->serializer->fromJson($json, TestNestedObject::class);
        $this->assertInstanceOf(TestNestedObject::class, $result);
        $this->assertInstanceOf(TestNestedChild::class, $result->nested);
        $this->assertEquals('bar', $result->nested->foo);
    }

    public function testNormalizeWithArray(): void
    {
        $data = ['a', 'b', 'c'];
        $result = $this->serializer->normalize($data);
        $this->assertEquals($data, $result);
    }

    public function testNormalizeWithAssociativeArray(): void
    {
        $data = ['name' => 'test', 'value' => 123];
        $result = $this->serializer->normalize($data);
        $this->assertEquals($data, $result);
    }

    public function testNormalizeWithObject(): void
    {
        // 使用 Valinor NormalizerBuilder 的 Format::array() 可以正常 normalize 对象为数组
        $data = new TestValinorObject('test', 123);
        $result = $this->serializer->normalize($data);
        $this->assertIsArray($result);
        $this->assertEquals('test', $result['name']);
        $this->assertEquals(123, $result['value']);
    }

    public function testNormalizeWithScalar(): void
    {
        $this->assertEquals('test', $this->serializer->normalize('test'));
        $this->assertEquals(123, $this->serializer->normalize(123));
        $this->assertTrue($this->serializer->normalize(true));
    }

    public function testDenormalizeWithClassName(): void
    {
        $data = ['name' => 'test', 'value' => 456];
        $result = $this->serializer->denormalize($data, TestValinorObject::class);
        $this->assertInstanceOf(TestValinorObject::class, $result);
        $this->assertEquals('test', $result->name);
        $this->assertEquals(456, $result->value);
    }

    public function testJsonOptions(): void
    {
        $data = ['name' => 'test', 'value' => 123];
        $result = $this->serializer->toJson($data, JSON_PRETTY_PRINT);
        $this->assertStringContainsString("\n", $result);
    }

    public function testFromJsonThrowsOnEmptyString(): void
    {
        // 空字符串会抛出 SerializeException（Valinor 适配器的行为）
        $this->expectException(\kuiper\serializer\exception\SerializeException::class);
        $this->serializer->fromJson('', TestValinorObject::class);
    }

    public function testFromJsonWithInvalidJson(): void
    {
        $this->expectException(exception\SerializeException::class);
        $this->serializer->fromJson('invalid json', TestValinorObject::class);
    }

    public function testFromJsonWithMappingError(): void
    {
        // 提供错误类型的字段
        // Valinor 适配器会抛出 SerializeException（但内部调用 getDescription() 有问题，会抛出 Error）
        $json = '{"name": 123, "value": "not a number"}';
        $this->expectException(\kuiper\serializer\exception\SerializeException::class);
        $this->serializer->fromJson($json, TestValinorObject::class);
    }
}
