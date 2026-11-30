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

namespace kuiper\rpc\tests\codec;

use kuiper\rpc\codec\CodecInterface;
use kuiper\rpc\codec\CodecRegistry;
use kuiper\rpc\exception\CodecNotFoundException;
use PHPUnit\Framework\TestCase;

/**
 * CodecRegistry::getCodec()：找不到匹配编解码器时必须抛出 CodecNotFoundException.
 */
class CodecRegistryGetCodecTest extends TestCase
{
    private static function codecThatSupports(string $protocol, string $serialization): CodecInterface
    {
        $codec = self::createStub(CodecInterface::class);
        $codec->method('supports')->willReturnCallback(
            static fn (string $p, string $s): bool => $p === $protocol && $s === $serialization
        );

        return $codec;
    }

    public function testGetCodecReturnsFirstMatchingCodec(): void
    {
        $first = self::codecThatSupports('http', 'jsonrpc');
        $second = self::codecThatSupports('http', 'tars');
        $registry = new CodecRegistry([$first, $second]);

        $this->assertSame($first, $registry->getCodec('http', 'jsonrpc'));
        $this->assertSame($second, $registry->getCodec('http', 'tars'));
    }

    public function testGetCodecThrowsWhenNoCodecMatches(): void
    {
        $codec = self::codecThatSupports('http', 'jsonrpc');
        $registry = new CodecRegistry([$codec]);

        try {
            $registry->getCodec('tcp', 'jsonrpc');
            self::fail('Expected CodecNotFoundException');
        } catch (CodecNotFoundException $e) {
            $this->assertSame("No codec found for protocol 'tcp' and serialization 'jsonrpc'", $e->getMessage());
            $this->assertSame('tcp', $e->getProtocol());
            $this->assertSame('jsonrpc', $e->getSerialization());
        }
    }

    public function testGetCodecThrowsOnEmptyRegistry(): void
    {
        $registry = new CodecRegistry();

        $this->expectException(CodecNotFoundException::class);
        $this->expectExceptionMessage("No codec found for protocol 'http' and serialization 'tars'");

        $registry->getCodec('http', 'tars');
    }

    public function testExceptionCarriesProtocolAndSerialization(): void
    {
        $exception = new CodecNotFoundException('grpc', 'protobuf');

        $this->assertSame('grpc', $exception->getProtocol());
        $this->assertSame('protobuf', $exception->getSerialization());
        $this->assertSame("No codec found for protocol 'grpc' and serialization 'protobuf'", $exception->getMessage());
    }
}
