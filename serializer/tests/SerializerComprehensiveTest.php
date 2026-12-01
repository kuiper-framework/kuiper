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
use kuiper\serializer\exception\TypeException;
use PHPUnit\Framework\TestCase;

/**
 * Serializer 综合测试套件.
 *
 * 测试序列化器的主要功能:
 * - 对象序列化/反序列化
 * - 数组处理
 * - JSON 转换
 * - 类型验证
 * - 安全性
 */
class SerializerComprehensiveTest extends TestCase
{
    private Serializer $serializer;

    protected function setUp(): void
    {
        $this->serializer = new Serializer();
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

    public function testNormalizeDeepNestedArray(): void
    {
        $data = [
            'level1' => [
                'level2' => [
                    'level3' => ['value'],
                ],
            ],
        ];
        $result = $this->serializer->normalize($data);
        $this->assertSame($data, $result);
    }

    // ========== 对象序列化测试 ==========

    public function testNormalizeStdClass(): void
    {
        $obj = new \stdClass();
        $obj->name = 'Alice';
        $obj->age = 30;

        $result = $this->serializer->normalize($obj);
        $this->assertIsArray($result);
    }

    public function testNormalizeArrayObject(): void
    {
        $obj = new \ArrayObject(['a' => 1, 'b' => 2]);
        $result = $this->serializer->normalize($obj);
        $this->assertIsArray($result);
    }

    // ========== JSON 序列化测试 ==========

    public function testToJsonWithArray(): void
    {
        $data = ['name' => 'Alice', 'age' => 30];
        $json = $this->serializer->toJson($data);
        $this->assertJson($json);
        $decoded = json_decode($json, true);
        $this->assertSame($data, $decoded);
    }

    public function testToJsonWithNestedArray(): void
    {
        $data = [
            'users' => [
                ['name' => 'Alice', 'age' => 30],
                ['name' => 'Bob', 'age' => 25],
            ],
        ];
        $json = $this->serializer->toJson($data);
        $this->assertJson($json);
        $decoded = json_decode($json, true);
        $this->assertSame($data, $decoded);
    }

    public function testToJsonWithEmptyArray(): void
    {
        $json = $this->serializer->toJson([]);
        $this->assertSame('[]', $json);
    }

    public function testToJsonWithEmptyObject(): void
    {
        $json = $this->serializer->toJson(new \stdClass());
        // stdClass with no properties normalizes to empty array, which JSON encodes as []
        $this->assertSame('[]', $json);
    }

    public function testToJsonWithUnicode(): void
    {
        $data = ['message' => '你好世界'];
        $json = $this->serializer->toJson($data);
        $this->assertJson($json);
        $decoded = json_decode($json, true);
        $this->assertSame('你好世界', $decoded['message']);
    }

    public function testToJsonWithSpecialCharacters(): void
    {
        $data = ['path' => 'C:\\Users\\test', 'quote' => "It's \"quoted\""];
        $json = $this->serializer->toJson($data);
        $this->assertJson($json);
        $decoded = json_decode($json, true);
        $this->assertSame($data, $decoded);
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
        $result = $this->serializer->fromJson($json, 'int[]');
        $this->assertSame([1, 2, 3], $result);
    }

    public function testFromJsonWithStringArray(): void
    {
        $json = '["a", "b", "c"]';
        $result = $this->serializer->fromJson($json, 'string[]');
        $this->assertSame(['a', 'b', 'c'], $result);
    }

    public function testFromJsonWithNestedArray(): void
    {
        $json = '[[1, 2], [3, 4]]';
        $result = $this->serializer->fromJson($json, 'int[][]');
        $this->assertSame([[1, 2], [3, 4]], $result);
    }

    // ========== 联合类型测试 ==========

    public function testUnionTypeStringInt(): void
    {
        $this->assertSame('hello', $this->serializer->denormalize('hello', 'string|int'));
        $this->assertSame(123, $this->serializer->denormalize(123, 'string|int'));
    }

    public function testUnionTypeStringIntFloat(): void
    {
        $this->assertSame('test', $this->serializer->denormalize('test', 'string|int|float'));
        $this->assertSame(42, $this->serializer->denormalize(42, 'string|int|float'));
        $this->assertSame(3.14, $this->serializer->denormalize(3.14, 'string|int|float'));
    }

    public function testUnionTypeWithNull(): void
    {
        $this->assertNull($this->serializer->denormalize(null, 'string|int|null'));
        $this->assertSame('test', $this->serializer->denormalize('test', 'string|int|null'));
        $this->assertSame(42, $this->serializer->denormalize(42, 'string|int|null'));
    }

    // ========== 类型转换测试 ==========

    public function testDenormalizeIntToString(): void
    {
        // 原断言固化了裸路径（validator 缺席）静默强转 int→string 的缺陷，
        // 与编译 validator 路径（string 仅接受 is_string）不一致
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

    public function testDenormalizeStringToBool(): void
    {
        $this->assertTrue($this->serializer->denormalize('1', 'bool'));
        $this->assertFalse($this->serializer->denormalize('0', 'bool'));
    }

    // ========== 安全性测试 ==========

    public function testFromJsonWithEmptyString(): void
    {
        $this->expectException(MalformedJsonException::class);
        $this->expectExceptionMessage('JSON string cannot be empty');
        $this->serializer->fromJson('', 'string');
    }

    public function testFromJsonWithWhitespaceOnly(): void
    {
        $this->expectException(MalformedJsonException::class);
        $this->serializer->fromJson('   ', 'string');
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

    public function testFromJsonWithMalformedJson(): void
    {
        $this->expectException(MalformedJsonException::class);
        $this->serializer->fromJson('{"unclosed": true', 'array');
    }

    // ========== 递归深度测试 ==========

    public function testNormalizeWithModerateDepth(): void
    {
        // 创建100层深度的数组
        $data = [];
        $current = &$data;
        for ($i = 0; $i < 100; ++$i) {
            $current['nested'] = [];
            $current = &$current['nested'];
        }
        $current['value'] = 'deep';

        // 100层应该正常工作
        $result = $this->serializer->normalize($data);
        $this->assertIsArray($result);
    }

    public function testNormalizeWithMaxAllowedDepth(): void
    {
        // 创建接近限制(256)的深度
        $data = [];
        $current = &$data;
        for ($i = 0; $i < 250; ++$i) {
            $current['nested'] = [];
            $current = &$current['nested'];
        }
        $current['value'] = 'deep';

        // 250层应该正常工作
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

        $this->expectException(exception\SerializeException::class);
        $this->expectExceptionMessage('Maximum recursion depth');
        $this->serializer->normalize($data);
    }

    // ========== 边界情况测试 ==========

    public function testNormalizeEmptyArray(): void
    {
        $result = $this->serializer->normalize([]);
        $this->assertSame([], $result);
    }

    public function testToJsonWithNull(): void
    {
        $json = $this->serializer->toJson(null);
        $this->assertSame('null', $json);
    }

    public function testToJsonWithTrue(): void
    {
        $json = $this->serializer->toJson(true);
        $this->assertSame('true', $json);
    }

    public function testToJsonWithFalse(): void
    {
        $json = $this->serializer->toJson(false);
        $this->assertSame('false', $json);
    }

    public function testToJsonWithZero(): void
    {
        $json = $this->serializer->toJson(0);
        $this->assertSame('0', $json);
    }

    public function testToJsonWithEmptyString(): void
    {
        $json = $this->serializer->toJson('');
        $this->assertSame('""', $json);
    }

    // ========== 性能测试 ==========

    public function testNormalizeLargeArrayPerformance(): void
    {
        $data = range(1, 10000);
        $start = microtime(true);
        $result = $this->serializer->normalize($data);
        $time = microtime(true) - $start;

        $this->assertSame($data, $result);
        $this->assertLessThan(0.1, $time, 'Large array normalization should be fast');
    }

    public function testToJsonLargeArrayPerformance(): void
    {
        $data = range(1, 1000);
        $start = microtime(true);
        $json = $this->serializer->toJson($data);
        $time = microtime(true) - $start;

        $this->assertJson($json);
        $this->assertLessThan(0.1, $time, 'Large array JSON encoding should be fast');
    }

    public function testFromJsonToArrayPerformance(): void
    {
        $json = json_encode(range(1, 1000));
        $start = microtime(true);
        $result = $this->serializer->fromJson($json, 'int[]');
        $time = microtime(true) - $start;

        $this->assertIsArray($result);
        $this->assertCount(1000, $result);
        $this->assertLessThan(0.1, $time, 'Large array JSON decoding should be fast');
    }

    // ========== 组合测试 ==========

    public function testSerializeDeserializeRoundTrip(): void
    {
        $original = [
            'name' => 'Alice',
            'age' => 30,
            'scores' => [95, 87, 92],
            'metadata' => [
                'created' => '2024-01-01',
                'updated' => '2024-01-15',
            ],
        ];

        // 序列化
        $json = $this->serializer->toJson($original);
        $this->assertJson($json);

        // 反序列化 - array type converts to indexed array, losing keys
        $restored = $this->serializer->fromJson($json, 'array');

        // 验证 - values are preserved but keys are lost for array<mixed> type
        $this->assertContains('Alice', $restored);
        $this->assertContains(30, $restored);
    }

    public function testNestedArrayRoundTrip(): void
    {
        $original = [
            [1, 2, 3],
            [4, 5, 6],
            [7, 8, 9],
        ];

        $json = $this->serializer->toJson($original);
        $restored = $this->serializer->fromJson($json, 'int[][]');

        $this->assertSame($original, $restored);
    }

    public function testMixedTypeArrayRoundTrip(): void
    {
        $original = [
            'string' => 'hello',
            'int' => 123,
            'float' => 3.14,
            'bool' => true,
            'null' => null,
            'array' => [1, 2, 3],
        ];

        $json = $this->serializer->toJson($original);
        // array<mixed> type converts to indexed array, losing keys
        $restored = $this->serializer->fromJson($json, 'array');

        // Verify values are preserved (keys are lost)
        $this->assertContains('hello', $restored);
        $this->assertContains(123, $restored);
        $this->assertContains(3.14, $restored);
        $this->assertContains(true, $restored);
        $this->assertContains(null, $restored);
    }
}
