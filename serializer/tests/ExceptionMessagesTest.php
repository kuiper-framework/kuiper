<?php

declare(strict_types=1);

namespace kuiper\serializer;

use CuyZ\Valinor\MapperBuilder;
use CuyZ\Valinor\NormalizerBuilder;
use kuiper\serializer\adapter\ValinorSerializerAdapter;
use kuiper\serializer\exception\MalformedJsonException;
use kuiper\serializer\exception\SerializeException;
use kuiper\serializer\exception\TypeException;
use kuiper\serializer\exception\UnexpectedValueException;
use kuiper\serializer\normalizer\ExceptionNormalizer;
use kuiper\serializer\normalizer\PhpEnumNormalizer;
use PHPUnit\Framework\TestCase;

/**
 * 错误报文契约测试（变异测试试点 #30 的幸存变异体修复）.
 *
 * Infection 的 Concat/Throw_/IncrementInteger 变异大面积幸存，说明异常
 * message/code 只有子串级断言：错误报文是 RPC 侧排障的直接依据，文案
 * 拼接顺序与边界值必须锁死，防止被无感修改。
 */
class ExceptionMessagesTest extends TestCase
{
    private Serializer $serializer;

    protected function setUp(): void
    {
        $this->serializer = new Serializer();
    }

    // ===== Serializer 错误路径 =====

    public function testDecodeJsonMessageContainsParserError(): void
    {
        try {
            Serializer::decodeJson('{');
            $this->fail('decodeJson 应抛 MalformedJsonException');
        } catch (MalformedJsonException $e) {
            // PHP 8.6 起 json 错误消息带位置后缀（"Syntax error near location 1:2"），
            // 断言稳定前缀；JsonException 前驱与 code 由后续断言锁定
            $this->assertStringStartsWith('Malformed JSON: Syntax error', $e->getMessage());
            $this->assertSame(0, $e->getCode());
            $this->assertInstanceOf(\JsonException::class, $e->getPrevious());
        }
    }

    public function testFromJsonExactlyAtMaxSizeIsAccepted(): void
    {
        // 恰好 MAX_JSON_SIZE (10MB) 的合法 JSON 必须放行：
        // 杀掉 > 边界变异（>=）与 MAX_JSON_SIZE ±1 常量变异
        $json = '"'.str_repeat('a', Serializer::getMaxJsonSize() - 2).'"';

        $this->assertSame(str_repeat('a', Serializer::getMaxJsonSize() - 2), $this->serializer->fromJson($json, 'string'));
    }

    public function testFromJsonOverMaxSizeIsRejected(): void
    {
        $json = str_repeat('a', Serializer::getMaxJsonSize() + 1);

        try {
            $this->serializer->fromJson($json, 'string');
            $this->fail('超限 JSON 应抛 MalformedJsonException');
        } catch (MalformedJsonException $e) {
            $this->assertSame(
                'JSON string exceeds maximum size of '.Serializer::getMaxJsonSize().' bytes',
                $e->getMessage()
            );
        }
    }

    public function testNullValueAgainstNonNullableTypeNamesTheType(): void
    {
        try {
            $this->serializer->fromJson('null', 'int');
            $this->fail('null 反序列化到 int 应抛 TypeException');
        } catch (TypeException $e) {
            $this->assertSame('Type int does not allow null value', $e->getMessage());
        }
    }

    public function testToJsonKeepsRawOutputWhenNoOptionsGiven(): void
    {
        // 默认 options=0：不得隐式加 JSON_HEX_TAG 等转义位
        $this->assertSame('"a<b"', $this->serializer->toJson('a<b'));
    }

    public function testNormalizeRejectsObjectNestingBeyondDepthLimit(): void
    {
        // 对象分支的深度上限：字段值由 ObjectNormalizer 走 serializer->normalize()
        // 重置计数，因此用数组层累计深度、末端放对象来命中 normalizeObjectWithDepth
        // 的边界（254 层 + 对象 = depth 256 不抛；255 层 + 对象 = 257 抛）
        $root = [];
        $cursor = &$root;
        for ($i = 0; $i < 255; ++$i) {
            $cursor['next'] = [];
            $cursor = &$cursor['next'];
        }
        $cursor['leaf'] = new \stdClass();

        $this->expectException(SerializeException::class);
        $this->expectExceptionMessage('Maximum recursion depth');

        $this->serializer->normalize($root);
    }

    public function testNormalizeAcceptsObjectAtDepthLimit(): void
    {
        // 254 层数组 + 对象恰好压线（depth 256），必须放行
        $root = [];
        $cursor = &$root;
        for ($i = 0; $i < 254; ++$i) {
            $cursor['next'] = [];
            $cursor = &$cursor['next'];
        }
        $cursor['leaf'] = new \stdClass();

        $this->serializer->normalize($root);
        $this->assertTrue(true, '边界深度不应抛异常');
    }

    public function testNormalizeAcceptsNestingAtDepthLimit(): void
    {
        // 恰好 MAX_RECURSION_DEPTH (256) 层属于合法输入（> 边界）：
        // 杀掉 depth > MAX 变异（>=）
        $root = [];
        $cursor = &$root;
        for ($i = 0; $i < Serializer::getMaxRecursionDepth(); ++$i) {
            $cursor['next'] = [];
            $cursor = &$cursor['next'];
        }

        $this->serializer->normalize($root);
        $this->assertTrue(true, '边界深度不应抛异常');
    }

    public function testMultiDimensionalArrayDenormalizeKeepsStructure(): void
    {
        // toArrayType 的 dimension-1 递归：string[][] 此前无类型级用例
        $result = $this->serializer->fromJson('[["x", "y"], ["z"]]', 'string[][]');

        $this->assertSame([['x', 'y'], ['z']], $result);
    }

    // ===== PhpEnumNormalizer 错误消息 =====

    public function testPhpEnumNormalizerNamesTheActualType(): void
    {
        $normalizer = new PhpEnumNormalizer();

        try {
            $normalizer->normalize('not an enum');
            $this->fail('非枚举应抛 InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('Expected Enum object, got string', $e->getMessage());
        }
    }

    // ===== ExceptionNormalizer 错误路径 =====

    private function encodeJsonPayload(array $data): string
    {
        return base64_encode(json_encode($data, JSON_THROW_ON_ERROR));
    }

    public function testUnknownExceptionClassIsReportedVerbatim(): void
    {
        $normalizer = new ExceptionNormalizer();

        try {
            $normalizer->denormalize(
                $this->encodeJsonPayload(['class' => 'NoSuchExceptionXYZ', 'message' => 'x']),
                \Exception::class
            );
            $this->fail('未知异常类应抛 UnexpectedValueException');
        } catch (UnexpectedValueException $e) {
            $this->assertSame('Exception class "NoSuchExceptionXYZ" does not exist', $e->getMessage());
        }
    }

    public function testNonExceptionTargetIsRefusedWithCannotConvert(): void
    {
        // payload 的 class 是 interface（通过存在性校验），但不是异常：
        // is_a 两个分支都落空 → 明确拒绝并保留双方类型名
        $normalizer = new ExceptionNormalizer();

        try {
            $normalizer->denormalize(
                $this->encodeJsonPayload(['class' => \Stringable::class, 'message' => 'x']),
                \Exception::class
            );
            $this->fail('非异常类型应被拒绝');
        } catch (UnexpectedValueException $e) {
            $this->assertSame('Cannot convert '.\Stringable::class.' to Exception', $e->getMessage());
        }
    }

    public function testReconstructedNonExceptionClassIsRejected(): void
    {
        // 目标类型与 payload class 一致但不是 Exception：重建后类型检查兜底
        $normalizer = new ExceptionNormalizer();

        try {
            $normalizer->denormalize(
                $this->encodeJsonPayload(['class' => \stdClass::class, 'message' => 'x']),
                \stdClass::class
            );
            $this->fail('重建出非异常对象应被拒绝');
        } catch (UnexpectedValueException $e) {
            $this->assertSame("Class '".\stdClass::class."' is not an Exception", $e->getMessage());
        }
    }

    public function testMissingCodeDefaultsToZero(): void
    {
        $normalizer = new ExceptionNormalizer();

        $exception = $normalizer->denormalize(
            $this->encodeJsonPayload(['class' => \RuntimeException::class, 'message' => 'no code']),
            \Exception::class
        );

        $this->assertInstanceOf(\RuntimeException::class, $exception);
        $this->assertSame(0, $exception->getCode(), 'code 缺省必须严格为 0');
        $this->assertSame('no code', $exception->getMessage());
    }

    public function testUnparseablePayloadNamesTheJsonError(): void
    {
        $normalizer = new ExceptionNormalizer();

        try {
            $normalizer->denormalize(base64_encode('random garbage payload'), \Exception::class);
            $this->fail('无法解析的报文应抛 UnexpectedValueException');
        } catch (UnexpectedValueException $e) {
            $this->assertStringStartsWith('Invalid exception data format: ', $e->getMessage());
        }
    }

    public function testNonStringPayloadIsRejected(): void
    {
        $normalizer = new ExceptionNormalizer();

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Bad exception data: []');

        $normalizer->denormalize([], \Exception::class);
    }

    // ===== ValinorSerializerAdapter 错误路径 =====

    private function createValinorAdapter(): ValinorSerializerAdapter
    {
        return new ValinorSerializerAdapter(
            (new MapperBuilder())->allowPermissiveTypes(),
            new NormalizerBuilder()
        );
    }

    public function testValinorJsonEncodeFailureThrowsSerializeExceptionWithCode(): void
    {
        $adapter = $this->createValinorAdapter();

        try {
            $adapter->toJson("\xB1\x31");
            $this->fail('非法 UTF-8 编码应抛 SerializeException');
        } catch (SerializeException $e) {
            $this->assertSame('Failed to encode JSON', $e->getMessage());
            $this->assertSame(0, $e->getCode());
            $this->assertInstanceOf(\JsonException::class, $e->getPrevious());
        }
    }

    public function testValinorToJsonWithOptionsAppliesOptionsBitwiseOr(): void
    {
        // options 参与 | 合并：非法 UTF-8 + 显式 options 时 JSON_THROW_ON_ERROR
        // 位必须保留（& 变异会丢掉抛错语义，返回值违反 string 签名）
        $adapter = $this->createValinorAdapter();

        $this->expectException(SerializeException::class);
        $adapter->toJson("\xB1\x31", JSON_UNESCAPED_UNICODE);
    }

    public function testValinorMappingErrorKeepsSignatureAndColon(): void
    {
        $adapter = $this->createValinorAdapter();

        try {
            $adapter->fromJson('{"nested": "not-an-object"}', \kuiper\serializer\fixtures\TestNestedObject::class);
            $this->fail('映射失败应抛 SerializeException');
        } catch (SerializeException $e) {
            $this->assertStringStartsWith(
                'Failed to map to '.\kuiper\serializer\fixtures\TestNestedObject::class.': ',
                $e->getMessage()
            );
            $this->assertSame(0, $e->getCode());
        }
    }
}
