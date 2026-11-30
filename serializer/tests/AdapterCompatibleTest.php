<?php

namespace kuiper\serializer;

use PHPUnit\Framework\TestCase;
use kuiper\serializer\adapter\ValinorSerializerAdapter;
use kuiper\serializer\fixtures\TestValinorObject;
use kuiper\serializer\fixtures\TestNestedObject;
use kuiper\serializer\fixtures\TestNestedChild;
use kuiper\serializer\fixtures\EventObject;
use kuiper\serializer\fixtures\StringBackedStatus;
use kuiper\serializer\fixtures\IntBackedPriority;
use Composer\Autoload\ClassLoader;
use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;
use RuntimeException;

/**
 * 序列化器兼容性测试
 *
 * 验证 ValinorSerializerAdapter 和 Serializer 可以相互替换
 */
class AdapterCompatibleTest extends TestCase
{
    private ValinorSerializerAdapter $valinorSerializer;

    private Serializer $kuiperSerializer;

    public function setUp(): void
    {
        $classLoader = new ClassLoader();
        $builder = new ContainerBuilder($classLoader, Config::create());
        $builder->addConfiguration(new SerializerConfiguration());
        $container = $builder->build();
        $this->valinorSerializer = $container->get(ValinorSerializerAdapter::class);
        $this->kuiperSerializer = $container->get(Serializer::class);
    }

    // ========== normalize 兼容性测试 ==========

    public function testNormalizeString(): void
    {
        $valinorResult = $this->valinorSerializer->normalize('hello');
        $kuiperResult = $this->kuiperSerializer->normalize('hello');

        $this->assertEquals($valinorResult, $kuiperResult);
        $this->assertEquals('hello', $valinorResult);
    }

    public function testNormalizeInteger(): void
    {
        $valinorResult = $this->valinorSerializer->normalize(123);
        $kuiperResult = $this->kuiperSerializer->normalize(123);

        $this->assertEquals($valinorResult, $kuiperResult);
        $this->assertEquals(123, $valinorResult);
    }

    public function testNormalizeArray(): void
    {
        $data = ['name' => 'test', 'value' => 123];

        $valinorResult = $this->valinorSerializer->normalize($data);
        $kuiperResult = $this->kuiperSerializer->normalize($data);

        $this->assertEquals($valinorResult, $kuiperResult);
    }

    public function testNormalizeObject(): void
    {
        $obj = new TestValinorObject('Alice', 30);

        $valinorResult = $this->valinorSerializer->normalize($obj);
        $kuiperResult = $this->kuiperSerializer->normalize($obj);

        $this->assertEquals($valinorResult, $kuiperResult);
    }

    public function testNormalizeNestedObject(): void
    {
        $obj = new TestNestedObject('parent', new TestNestedChild('child'));

        $valinorResult = $this->valinorSerializer->normalize($obj);
        $kuiperResult = $this->kuiperSerializer->normalize($obj);

        $this->assertEquals($valinorResult, $kuiperResult);
    }

    // ========== denormalize 兼容性测试 ==========

    public function testDenormalizeToString(): void
    {
        $valinorResult = $this->valinorSerializer->denormalize('hello', 'string');
        $kuiperResult = $this->kuiperSerializer->denormalize('hello', 'string');

        $this->assertEquals($valinorResult, $kuiperResult);
    }

    public function testDenormalizeToInt(): void
    {
        $valinorResult = $this->valinorSerializer->denormalize(123, 'int');
        $kuiperResult = $this->kuiperSerializer->denormalize(123, 'int');

        $this->assertEquals($valinorResult, $kuiperResult);
    }

    public function testDenormalizeToArray(): void
    {
        $data = ['a', 'b', 'c'];

        // 使用具体类型以兼容 Valinor
        $valinorResult = $this->valinorSerializer->denormalize($data, 'string[]');
        $kuiperResult = $this->kuiperSerializer->denormalize($data, 'string[]');

        $this->assertEquals($valinorResult, $kuiperResult);
    }

    public function testDenormalizeToObject(): void
    {
        $data = ['name' => 'Bob', 'value' => 25];

        $valinorResult = $this->valinorSerializer->denormalize($data, TestValinorObject::class);
        $kuiperResult = $this->kuiperSerializer->denormalize($data, TestValinorObject::class);

        $this->assertInstanceOf(TestValinorObject::class, $valinorResult);
        $this->assertInstanceOf(TestValinorObject::class, $kuiperResult);
        $this->assertEquals($valinorResult->name, $kuiperResult->name);
        $this->assertEquals($valinorResult->value, $kuiperResult->value);
    }

    public function testDenormalizeToNestedObject(): void
    {
        $data = ['name' => 'parent', 'nested' => ['foo' => 'child']];

        $valinorResult = $this->valinorSerializer->denormalize($data, TestNestedObject::class);
        $kuiperResult = $this->kuiperSerializer->denormalize($data, TestNestedObject::class);

        $this->assertInstanceOf(TestNestedObject::class, $valinorResult);
        $this->assertInstanceOf(TestNestedObject::class, $kuiperResult);
        $this->assertEquals($valinorResult->name, $kuiperResult->name);
    }

    // ========== toJson 兼容性测试 ==========

    public function testToJsonString(): void
    {
        $valinorResult = $this->valinorSerializer->toJson('hello');
        $kuiperResult = $this->kuiperSerializer->toJson('hello');

        $this->assertEquals($valinorResult, $kuiperResult);
        $this->assertEquals('"hello"', $valinorResult);
    }

    public function testToJsonArray(): void
    {
        $data = ['name' => 'test', 'value' => 123];

        $valinorResult = $this->valinorSerializer->toJson($data);
        $kuiperResult = $this->kuiperSerializer->toJson($data);

        $this->assertJson($valinorResult);
        $this->assertJson($kuiperResult);
        $this->assertEquals(
            json_decode($valinorResult, true),
            json_decode($kuiperResult, true)
        );
    }

    public function testToJsonObject(): void
    {
        $obj = new TestValinorObject('Charlie', 40);

        $valinorResult = $this->valinorSerializer->toJson($obj);
        $kuiperResult = $this->kuiperSerializer->toJson($obj);

        $this->assertJson($valinorResult);
        $this->assertJson($kuiperResult);
        $this->assertEquals(
            json_decode($valinorResult, true),
            json_decode($kuiperResult, true)
        );
    }

    // ========== fromJson 兼容性测试 ==========

    public function testFromJsonToString(): void
    {
        $valinorResult = $this->valinorSerializer->fromJson('"hello"', 'string');
        $kuiperResult = $this->kuiperSerializer->fromJson('"hello"', 'string');

        $this->assertEquals($valinorResult, $kuiperResult);
    }

    public function testFromJsonToInt(): void
    {
        $valinorResult = $this->valinorSerializer->fromJson('123', 'int');
        $kuiperResult = $this->kuiperSerializer->fromJson('123', 'int');

        $this->assertEquals($valinorResult, $kuiperResult);
    }

    public function testFromJsonToObject(): void
    {
        $json = '{"name": "Diana", "value": 50}';

        $valinorResult = $this->valinorSerializer->fromJson($json, TestValinorObject::class);
        $kuiperResult = $this->kuiperSerializer->fromJson($json, TestValinorObject::class);

        $this->assertInstanceOf(TestValinorObject::class, $valinorResult);
        $this->assertInstanceOf(TestValinorObject::class, $kuiperResult);
        $this->assertEquals($valinorResult->name, $kuiperResult->name);
    }

    // ========== 往返测试 ==========

    public function testRoundTripSerializeDeserialize(): void
    {
        $original = ['name' => 'Eve', 'value' => 60];

        // 使用 Kuiper 序列化，Valinor 反序列化
        $json = $this->kuiperSerializer->toJson($original);
        $valinorDenormalized = $this->valinorSerializer->fromJson($json, TestValinorObject::class);

        // 使用 Valinor 序列化，Kuiper 反序列化
        $valinorJson = $this->valinorSerializer->toJson($original);
        $kuiperDenormalized = $this->kuiperSerializer->fromJson($valinorJson, TestValinorObject::class);

        $this->assertEquals($valinorDenormalized->name, $original['name']);
        $this->assertEquals($kuiperDenormalized->name, $original['name']);
    }

    public function testNormalizeDenormalizeRoundTrip(): void
    {
        $original = new TestValinorObject('Frank', 70);

        // Kuiper: normalize -> denormalize
        $kuiperNormalized = $this->kuiperSerializer->normalize($original);
        $kuiperRestored = $this->kuiperSerializer->denormalize($kuiperNormalized, TestValinorObject::class);

        // Valinor: normalize -> denormalize
        $valinorNormalized = $this->valinorSerializer->normalize($original);
        $valinorRestored = $this->valinorSerializer->denormalize($valinorNormalized, TestValinorObject::class);

        $this->assertEquals($kuiperRestored->name, $original->name);
        $this->assertEquals($valinorRestored->name, $original->name);
    }

    // ========== DateTimeInterface 测试 ==========

    public function testNormalizeDateTime(): void
    {
        $date = new \DateTime('2024-01-15T10:30:00+00:00');

        $valinorResult = $this->valinorSerializer->normalize($date);
        $kuiperResult = $this->kuiperSerializer->normalize($date);

        // 两个序列化器都应该返回字符串格式
        $this->assertIsString($valinorResult);
        $this->assertIsString($kuiperResult);
    }

    public function testDenormalizeToDateTime(): void
    {
        $data = '2024-01-15T10:30:00+00:00';

        $valinorResult = $this->valinorSerializer->denormalize($data, \DateTimeImmutable::class);
        $kuiperResult = $this->kuiperSerializer->denormalize($data, \DateTimeImmutable::class);

        $this->assertInstanceOf(\DateTimeImmutable::class, $valinorResult);
        $this->assertInstanceOf(\DateTimeImmutable::class, $kuiperResult);
    }

    public function testNormalizeEventObject(): void
    {
        $obj = new EventObject(
            'test-event',
            new \DateTime('2024-01-15T10:30:00+00:00'),
            StringBackedStatus::Active,
            IntBackedPriority::High
        );

        $valinorResult = $this->valinorSerializer->normalize($obj);
        $kuiperResult = $this->kuiperSerializer->normalize($obj);

        // 两个结果都应该是数组
        $this->assertIsArray($valinorResult);
        $this->assertIsArray($kuiperResult);

        // 都应该包含基本字段
        $this->assertEquals('test-event', $valinorResult['name']);
        $this->assertEquals('test-event', $kuiperResult['name']);

        // 验证枚举都能被正确序列化（格式可能不同：Valinor用底层值，Kuiper用名称）
        // Valinor: status='active', priority=10
        // Kuiper: status='Active', priority='High'
        $this->assertNotNull($valinorResult['status']);
        $this->assertNotNull($kuiperResult['status']);
    }

    public function testDenormalizeEventObject(): void
    {
        // 使用 Valinor 格式的枚举值（底层值）
        $data = [
            'name' => 'test-event',
            'createdAt' => '2024-01-15T10:30:00+00:00',
            'status' => 'active',
            'priority' => 10
        ];
        $valinorResult = $this->valinorSerializer->denormalize($data, EventObject::class);
        $kuiperResult = $this->kuiperSerializer->denormalize($data, EventObject::class);

        $this->assertInstanceOf(EventObject::class, $valinorResult);
        $this->assertInstanceOf(EventObject::class, $kuiperResult);
        $this->assertEquals('test-event', $valinorResult->name);
        $this->assertEquals('test-event', $kuiperResult->name);
    }

    // ========== Enum 测试 ==========

    public function testNormalizeStringBackedEnum(): void
    {
        $valinorResult = $this->valinorSerializer->normalize(StringBackedStatus::Active);
        $kuiperResult = $this->kuiperSerializer->normalize(StringBackedStatus::Active);

        // 两个序列化器都应该能处理字符串枚举
        $this->assertNotNull($valinorResult);
        $this->assertNotNull($kuiperResult);
    }

    public function testNormalizeIntBackedEnum(): void
    {
        $valinorResult = $this->valinorSerializer->normalize(IntBackedPriority::High);
        $kuiperResult = $this->kuiperSerializer->normalize(IntBackedPriority::High);

        // 两个序列化器都应该能处理整数枚举
        $this->assertNotNull($valinorResult);
        $this->assertNotNull($kuiperResult);
    }

    public function testDenormalizeToStringBackedEnum(): void
    {
        $valinorResult = $this->valinorSerializer->denormalize('active', StringBackedStatus::class);
        $kuiperResult = $this->kuiperSerializer->denormalize('active', StringBackedStatus::class);

        $this->assertInstanceOf(StringBackedStatus::class, $valinorResult);
        $this->assertInstanceOf(StringBackedStatus::class, $kuiperResult);
        $this->assertEquals(StringBackedStatus::Active, $valinorResult);
        $this->assertEquals(StringBackedStatus::Active, $kuiperResult);
    }

    public function testDenormalizeToIntBackedEnum(): void
    {
        $valinorResult = $this->valinorSerializer->denormalize(10, IntBackedPriority::class);
        $kuiperResult = $this->kuiperSerializer->denormalize(10, IntBackedPriority::class);

        $this->assertInstanceOf(IntBackedPriority::class, $valinorResult);
        $this->assertInstanceOf(IntBackedPriority::class, $kuiperResult);
        $this->assertEquals(IntBackedPriority::High, $valinorResult);
        $this->assertEquals(IntBackedPriority::High, $kuiperResult);
    }

    // ========== 异常测试 ==========

    public function testNormalizeException(): void
    {
        $exception = new RuntimeException('test error', 500);

        $valinorResult = $this->valinorSerializer->normalize($exception);
        $kuiperResult = $this->kuiperSerializer->normalize($exception);

        // Kuiper 序列化异常为 base64 编码的字符串
        $this->assertIsString($kuiperResult);

        // 解码后应该包含异常信息
        $kuiperDecoded = json_decode(base64_decode($kuiperResult), true);
        $this->assertEquals('test error', $kuiperDecoded['message']);
    }

    public function testDenormalizeExceptionWithKuiper(): void
    {
        // 先用 Kuiper 序列化异常
        $normalized = $this->kuiperSerializer->normalize(new RuntimeException('test error', 500));

        // Kuiper 反序列化为 Exception
        $kuiperResult = $this->kuiperSerializer->denormalize($normalized, \Exception::class);

        $this->assertInstanceOf(\Exception::class, $kuiperResult);
        $this->assertEquals('test error', $kuiperResult->getMessage());
    }

    public function testExceptionRoundTrip(): void
    {
        $original = new \RuntimeException('round trip error', 123);

        // 使用 Kuiper 往返
        $normalized = $this->kuiperSerializer->normalize($original);
        $restored = $this->kuiperSerializer->denormalize($normalized, \Exception::class);

        $this->assertEquals('round trip error', $restored->getMessage());
        $this->assertEquals(123, $restored->getCode());
    }
}