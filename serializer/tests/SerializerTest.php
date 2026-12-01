<?php

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace kuiper\serializer;

use kuiper\serializer\exception\MalformedJsonException;
use kuiper\serializer\exception\SerializeException;
use kuiper\serializer\exception\TypeException;
use kuiper\serializer\normalizer\DateTimeNormalizer;
use kuiper\serializer\normalizer\ExceptionNormalizer;
use kuiper\serializer\fixtures\TestNestedChild;
use kuiper\serializer\fixtures\TestNestedObject;
use kuiper\serializer\normalizer\PhpEnumNormalizer;
use PHPUnit\Framework\TestCase;

class SerializerTest extends TestCase
{
    private Serializer $serializer;

    protected function setUp(): void
    {
        $this->serializer = new Serializer(
            normalizers: [
                \DateTimeInterface::class => new DateTimeNormalizer(),
                \Exception::class => new ExceptionNormalizer(),
                \UnitEnum::class => new PhpEnumNormalizer(),
            ],
        );
    }

    // ========== 基础类型序列化测试 ==========

    /**
     * 裸路径（new Serializer()，没有编译验证器）下，composite 成员的数组类型
     * 必须递归走 isValidFallback：Foo[]|Bar[] 的元素是原始 JSON 数组而不是对象
     * 实例，落到 CompositeTypeFilter 的成员 isValid 会被误杀.
     */
    public function testDenormalizeCompositeOfClassArraysWithoutValidator(): void
    {
        $serializer = new Serializer();
        $type = TestNestedChild::class.'[]|'.TestNestedObject::class.'[]';

        /** @var array<int, TestNestedChild> $result */
        $result = $serializer->denormalize([['foo' => 'bar']], $type);

        $this->assertCount(1, $result);
        $this->assertInstanceOf(TestNestedChild::class, $result[0]);
        $this->assertSame('bar', $result[0]->foo);
    }

    public function testNormalizeString(): void
    {
        $result = $this->serializer->normalize('hello');
        $this->assertSame('hello', $result);
    }

    public function testNormalizeInteger(): void
    {
        $result = $this->serializer->normalize(123);
        $this->assertSame(123, $result);
    }

    public function testNormalizeFloat(): void
    {
        $result = $this->serializer->normalize(3.14);
        $this->assertSame(3.14, $result);
    }

    public function testNormalizeBoolean(): void
    {
        $this->assertTrue($this->serializer->normalize(true));
        $this->assertFalse($this->serializer->normalize(false));
    }

    public function testNormalizeNull(): void
    {
        $result = $this->serializer->normalize(null);
        $this->assertNull($result);
    }

    // ========== 数组序列化测试 ==========

    public function testNormalizeArray(): void
    {
        $data = ['a' => 1, 'b' => 2, 'c' => 3];
        $result = $this->serializer->normalize($data);
        $this->assertSame($data, $result);
    }

    public function testNormalizeIndexedArray(): void
    {
        $data = [1, 2, 3];
        $result = $this->serializer->normalize($data);
        $this->assertSame($data, $result);
    }

    public function testNormalizeNestedArray(): void
    {
        $data = [
            'users' => [
                ['name' => 'Alice', 'age' => 30],
                ['name' => 'Bob', 'age' => 25],
            ],
        ];
        $result = $this->serializer->normalize($data);
        $this->assertSame($data, $result);
    }

    /**
     * 回归：JsonSerializable 的产物曾原样返回，嵌套对象绕过 normalizer
     * （DateTime 输出 {"date":...,"timezone_type":...} 而非 RFC3339）.
     */
    public function testJsonSerializableResultIsNormalizedRecursively(): void
    {
        $wrapped = new class(new \DateTime('2026-01-02 03:04:05', new \DateTimeZone('UTC'))) implements \JsonSerializable {
            public function __construct(private \DateTime $when)
            {
            }

            public function jsonSerialize(): mixed
            {
                return ['when' => $this->when];
            }
        };

        $json = $this->serializer->toJson($wrapped);
        $this->assertSame(
            ['when' => '2026-01-02T03:04:05+00:00'],
            json_decode($json, true, 512, JSON_THROW_ON_ERROR)
        );
    }

    // ========== 对象序列化测试 ==========

    public function testNormalizeObject(): void
    {
        $obj = new \stdClass();
        $obj->name = 'Alice';
        $obj->age = 30;

        $result = $this->serializer->normalize($obj);
        // stdClass without getters returns empty array from ObjectNormalizer
        $this->assertIsArray($result);
        $this->assertEmpty($result);
    }

    public function testNormalizeDateTime(): void
    {
        $date = new \DateTime('2024-01-01 12:00:00', new \DateTimeZone('UTC'));
        $result = $this->serializer->normalize($date);
        // DateTime normalizes to an array containing timezone and timestamp info
        $this->assertIsString($result);
        $this->assertEquals('2024-01-01T12:00:00+00:00', $result);
    }

    // ========== JSON 序列化测试 ==========

    public function testToJsonWithString(): void
    {
        $json = $this->serializer->toJson('hello');
        $this->assertSame('"hello"', $json);
    }

    public function testToJsonWithArray(): void
    {
        $data = ['name' => 'Alice', 'age' => 30];
        $json = $this->serializer->toJson($data);
        $this->assertJson($json);
        $decoded = json_decode($json, true);
        $this->assertSame($data, $decoded);
    }

    public function testToJsonWithObject(): void
    {
        $obj = new \stdClass();
        $obj->name = 'Alice';
        $obj->age = 30;

        $json = $this->serializer->toJson($obj);
        $this->assertJson($json);
    }

    public function testToJsonWithEmptyArray(): void
    {
        $json = $this->serializer->toJson([]);
        $this->assertSame('[]', $json);
    }

    // ========== JSON 反序列化测试 ==========

    public function testFromJsonWithString(): void
    {
        $result = $this->serializer->fromJson('"hello"', 'string');
        $this->assertSame('hello', $result);
    }

    public function testFromJsonWithInteger(): void
    {
        $result = $this->serializer->fromJson('123', 'int');
        $this->assertSame(123, $result);
    }

    public function testFromJsonWithFloat(): void
    {
        $result = $this->serializer->fromJson('3.14', 'float');
        $this->assertSame(3.14, $result);
    }

    public function testFromJsonWithBoolean(): void
    {
        $this->assertTrue($this->serializer->fromJson('true', 'bool'));
        $this->assertFalse($this->serializer->fromJson('false', 'bool'));
    }

    public function testFromJsonWithNull(): void
    {
        $result = $this->serializer->fromJson('null', 'mixed');
        $this->assertNull($result);
    }

    public function testFromJsonWithArray(): void
    {
        $json = '[1, 2, 3]';
        $result = $this->serializer->fromJson($json, 'array<int>');
        $this->assertSame([1, 2, 3], $result);
    }

    public function testFromJsonWithObject(): void
    {
        $json = '{"name":"Alice","age":30}';
        // Using array type (mixed[]) produces indexed array values only
        $result = $this->serializer->fromJson($json, 'array');
        $this->assertIsArray($result);
        // Keys are lost when using array<mixed> type, only values preserved
        $this->assertContains('Alice', $result);
        $this->assertContains(30, $result);
    }

    // ========== 联合类型测试 ==========

    public function testUnionTypeStringInt(): void
    {
        $this->assertSame('hello', $this->serializer->denormalize('hello', 'string|int'));
        $this->assertSame(123, $this->serializer->denormalize(123, 'string|int'));
    }

    public function testUnionTypeWithNull(): void
    {
        $this->assertNull($this->serializer->denormalize(null, 'string|int|null'));
        $this->assertSame('test', $this->serializer->denormalize('test', 'string|int|null'));
        $this->assertSame(42, $this->serializer->denormalize(42, 'string|int|null'));
    }

    // ========== 安全性测试 ==========

    public function testFromJsonWithEmptyString(): void
    {
        $this->expectException(MalformedJsonException::class);
        $this->expectExceptionMessage('JSON string cannot be empty');
        $this->serializer->fromJson('', 'string');
    }

    public function testFromJsonWithTooLargeJson(): void
    {
        $largeJson = str_repeat('a', 11_000_000); // > 10MB
        $this->expectException(MalformedJsonException::class);
        $this->expectExceptionMessage('exceeds maximum size');
        $this->serializer->fromJson($largeJson, 'string');
    }

    public function testFromJsonWithInvalidJson(): void
    {
        $this->expectException(MalformedJsonException::class);
        $this->serializer->fromJson('{invalid json}', 'array');
    }

    public function testDenormalizeWithTypeMismatch(): void
    {
        $this->expectException(TypeException::class);
        $this->expectExceptionMessage('does not allow null value');
        $this->serializer->denormalize(null, 'string'); // string 不允许 null
    }

    public function testDenormalizeWithInvalidValue(): void
    {
        // 原期望 UnexpectedValueException 固化了裸路径的拦截时机：数组类型
        // 校验回退 isValid 后由统一的 TypeException 提前拦截（两者同属
        // SerializeException 层级，TypeException 语义更准确）
        $this->expectException(TypeException::class);
        $this->serializer->denormalize('not an array', 'array');
    }

    // ========== 递归深度测试 ==========

    public function testNormalizeWithDeepNesting(): void
    {
        // 创建深度嵌套的数组
        $data = [];
        $current = &$data;
        for ($i = 0; $i < 100; ++$i) {
            $current['nested'] = [];
            $current = &$current['nested'];
        }
        $current['value'] = 'deep';

        // 100 层应该正常工作
        $result = $this->serializer->normalize($data);
        $this->assertIsArray($result);
    }

    public function testNormalizeWithExcessiveDepth(): void
    {
        // 创建超过 MAX_RECURSION_DEPTH (256) 的深度
        $data = [];
        $current = &$data;
        for ($i = 0; $i < 300; ++$i) {
            $current['nested'] = [];
            $current = &$current['nested'];
        }

        $this->expectException(SerializeException::class);
        $this->expectExceptionMessage('Maximum recursion depth');
        $this->serializer->normalize($data);
    }

    // ========== 自定义 Normalizer 测试 ==========

    public function testCustomNormalizer(): void
    {
        $customNormalizer = new class implements NormalizerInterface {
            public function normalize(mixed $data): mixed
            {
                if ($data instanceof \DateTime) {
                    return $data->format('Y-m-d');
                }

                return $data;
            }

            public function denormalize(mixed $data, \kuiper\reflection\ReflectionTypeInterface|string $className): mixed
            {
                return $data;
            }
        };

        $serializer = new Serializer(null, [\DateTime::class => $customNormalizer]);
        $date = new \DateTime('2024-01-15');

        $result = $serializer->normalize($date);
        $this->assertSame('2024-01-15', $result);
    }

    // ========== 边界情况测试 ==========

    public function testNormalizeWithEmptyObject(): void
    {
        $obj = new \stdClass();
        $result = $this->serializer->normalize($obj);
        $this->assertIsArray($result);
        $this->assertEmpty($result);
    }

    public function testToJsonWithUnicode(): void
    {
        $data = ['message' => '你好世界 🌍'];
        $json = $this->serializer->toJson($data);
        $this->assertJson($json);
        // PHP's json_encode escapes Unicode by default
        // Decode and verify the content is preserved
        $decoded = json_decode($json, true);
        $this->assertSame('你好世界 🌍', $decoded['message']);
    }

    public function testToJsonWithSpecialCharacters(): void
    {
        $data = ['path' => 'C:\\Users\\test', 'quote' => "It's \"quoted\""];
        $json = $this->serializer->toJson($data);
        $this->assertJson($json);
        $decoded = json_decode($json, true);
        $this->assertSame($data, $decoded);
    }

    // ========== 性能测试 ==========

    public function testNormalizeLargeArray(): void
    {
        $data = range(1, 10000);
        $start = microtime(true);
        $result = $this->serializer->normalize($data);
        $time = microtime(true) - $start;

        $this->assertSame($data, $result);
        $this->assertLessThan(0.1, $time, 'Large array normalization should be fast');
    }

    public function testToJsonLargeArray(): void
    {
        $data = range(1, 1000);
        $start = microtime(true);
        $json = $this->serializer->toJson($data);
        $time = microtime(true) - $start;

        $this->assertJson($json);
        $this->assertLessThan(0.1, $time, 'Large array JSON encoding should be fast');
    }

    // ========== 循环引用测试 ==========

    public function testNormalizeCircularReference(): void
    {
        $obj = new \stdClass();
        $obj->name = 'Parent';
        $obj->child = new \stdClass();
        $obj->child->name = 'Child';
        $obj->child->parent = $obj; // 循环引用

        // 应该能处理循环引用(可能抛出异常或返回特殊格式)
        try {
            $result = $this->serializer->normalize($obj);
            // 如果没有抛出异常,验证结果
            $this->assertIsArray($result);
        } catch (\Exception $e) {
            // 循环引用异常是可以接受的
            $this->assertStringContainsString('recursion', strtolower($e->getMessage()));
        }
    }

    // ========== 类型转换测试 ==========

    public function testDenormalizeIntToString(): void
    {
        // 原断言 assertSame('123', ...) 固化了裸路径（validator 缺席）静默强转
        // int→string 的缺陷：与编译 validator 路径（string 仅接受 is_string）
        // 不一致。回退 isValid 后两条路径行为一致，数字不再被静默转成字符串
        $this->expectException(TypeException::class);
        $this->serializer->denormalize(123, 'string');
    }

    public function testDenormalizeStringToInt(): void
    {
        $result = $this->serializer->denormalize('123', 'int');
        $this->assertSame(123, $result);
    }

    public function testDenormalizeStringToFloat(): void
    {
        $result = $this->serializer->denormalize('3.14', 'float');
        $this->assertSame(3.14, $result);
    }

    public function testDenormalizeNumericStringToBool(): void
    {
        $this->assertTrue($this->serializer->denormalize('1', 'bool'));
        $this->assertFalse($this->serializer->denormalize('0', 'bool'));
    }
}
