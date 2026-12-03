<?php

declare(strict_types=1);

namespace kuiper\serializer\normalizer;

use kuiper\serializer\exception\UnexpectedValueException;
use PHPUnit\Framework\TestCase;

/**
 * 错误报文格式向后兼容：v0.9 只产出 base64(json)，但必须能解 v0.8 的
 * base64(php serialize)。
 *
 * 滚动升级期 v0.9 客户端会收到 v0.8 服务端下发的错误报文，若只认 json，
 * 原始 error 的 class/message/code 会全部丢失（报告 §6.3）。
 */
class ExceptionNormalizerCompatTest extends TestCase
{
    private ExceptionNormalizer $normalizer;

    protected function setUp(): void
    {
        $this->normalizer = new ExceptionNormalizer();
    }

    public function testDenormalizeV08SerializedPayload(): void
    {
        // v0.8 的 ExceptionNormalizer::normalize 产出 base64(serialize(数组))
        $serialized = serialize([
            'class' => \RuntimeException::class,
            'message' => 'upstream failed',
            'code' => 1011402,
        ]);

        $exception = $this->normalizer->denormalize(base64_encode($serialized), \Exception::class);

        $this->assertInstanceOf(\RuntimeException::class, $exception);
        $this->assertSame('upstream failed', $exception->getMessage());
        $this->assertSame(1011402, $exception->getCode());
    }

    public function testDenormalizeV08SampleFromReport(): void
    {
        // 报告 §6.3 的真实样例：v0.8 服务端（swoole）下发的错误报文 payload。
        // 类不在当前 autoload 里时仍应保留原始类名（错误消息里可见），
        // 但不能再把整个 v0.8 报文当成坏数据（json 解码失败即抛）而丢掉全部信息。
        $payload = 'a:3:{s:5:"class";s:40:"winwin\support\exception\ServerException";'
            .'s:7:"message";s:28:"[1011400] 接口调用失败";s:4:"code";i:1011400;}';

        try {
            $this->normalizer->denormalize(base64_encode($payload), \Exception::class);
            $this->fail('未知异常类不应静默成功');
        } catch (UnexpectedValueException $e) {
            // 无法实例化未知类时会抛错，但错误消息里带原始类名，便于排障
            $this->assertStringContainsString('winwin\support\exception\ServerException', $e->getMessage());
        }
    }

    public function testJsonPayloadStillWins(): void
    {
        // v0.9 现路径不变：base64(json) 优先，返回的异常带 class/message/code
        $json = json_encode([
            'class' => \InvalidArgumentException::class,
            'message' => 'bad input',
            'code' => 7,
        ], JSON_THROW_ON_ERROR);

        $exception = $this->normalizer->denormalize(base64_encode($json), \Exception::class);

        $this->assertInstanceOf(\InvalidArgumentException::class, $exception);
        $this->assertSame('bad input', $exception->getMessage());
        $this->assertSame(7, $exception->getCode());
    }

    public function testNormalizeKeepsJsonFormat(): void
    {
        // encode 侧不回退：始终 base64(json)，不得改回 php serialize
        $encoded = $this->normalizer->normalize(new \RuntimeException('boom', 42));

        $this->assertIsString($encoded);
        $decoded = json_decode(base64_decode($encoded, true), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        $this->assertSame(\RuntimeException::class, $decoded['class']);
        $this->assertSame('boom', $decoded['message']);
        $this->assertSame(42, $decoded['code']);
    }

    public function testInvalidBase64IsRejected(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Failed to decode base64 data');

        $this->normalizer->denormalize('not-base64!!!', \Exception::class);
    }

    public function testNeitherJsonNorSerializedIsRejected(): void
    {
        // 合法 base64，但既不是 JSON 也不是 php serialize
        $this->expectException(UnexpectedValueException::class);

        $this->normalizer->denormalize(base64_encode('random garbage payload'), \Exception::class);
    }

    public function testSerializedPayloadWithoutClassIsRejected(): void
    {
        // serialize 能解，但缺少必需字段 → 仍按坏数据拒绝
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Missing class name in exception data');

        $encoded = base64_encode(serialize(['message' => 'no class here', 'code' => 1]));
        $this->normalizer->denormalize($encoded, \Exception::class);
    }
}
