<?php

declare(strict_types=1);

namespace kuiper\serializer\normalizer;

use PHPUnit\Framework\TestCase;

/**
 * 异常序列化只暴露 class/message/code，不得泄露服务器绝对路径。
 */
class ExceptionNormalizerPayloadTest extends TestCase
{
    public function testNormalizedExceptionHasNoFileAndLine(): void
    {
        $normalizer = new ExceptionNormalizer();

        $encoded = $normalizer->normalize(new \RuntimeException('boom'));
        $this->assertIsString($encoded);

        $decoded = json_decode(base64_decode($encoded, true), true);

        $this->assertIsArray($decoded);
        $this->assertSame(\RuntimeException::class, $decoded['class']);
        $this->assertSame('boom', $decoded['message']);
        $this->assertSame(0, $decoded['code']);
        $this->assertArrayNotHasKey('file', $decoded);
        $this->assertArrayNotHasKey('line', $decoded);
    }
}
