<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\codec;

use kuiper\rpc\codec\CodecInterface;
use kuiper\rpc\codec\CodecRegistry;
use kuiper\rpc\codec\ResponseCodecInterface;
use PHPUnit\Framework\TestCase;

class CodecRegistryTest extends TestCase
{
    public function testGetRequestCodecReturnsFirstMatchingCodec(): void
    {
        $httpCodec = $this->createMock(CodecInterface::class);
        $httpCodec->method('supports')
            ->willReturnCallback(fn (string $p, string $s) => $p === 'http' && $s === 'jsonrpc');

        $tcpCodec = $this->createMock(CodecInterface::class);
        $tcpCodec->method('supports')
            ->willReturnCallback(fn (string $p, string $s) => $p === 'tcp' && $s === 'jsonrpc');

        $registry = new CodecRegistry([$httpCodec, $tcpCodec]);

        $this->assertSame($httpCodec, $registry->getRequestCodec('http', 'jsonrpc'));
        $this->assertSame($tcpCodec, $registry->getRequestCodec('tcp', 'jsonrpc'));
    }

    public function testGetResponseCodecReturnsFirstMatchingCodec(): void
    {
        $httpCodec = $this->createMock(ResponseCodecInterface::class);
        $httpCodec->method('supports')
            ->willReturnCallback(fn (string $p, string $s) => $p === 'http' && $s === 'jsonrpc');

        $tcpCodec = $this->createMock(ResponseCodecInterface::class);
        $tcpCodec->method('supports')
            ->willReturnCallback(fn (string $p, string $s) => $p === 'tcp' && $s === 'jsonrpc');

        $registry = new CodecRegistry([$httpCodec, $tcpCodec]);

        $this->assertSame($httpCodec, $registry->getResponseCodec('http', 'jsonrpc'));
        $this->assertSame($tcpCodec, $registry->getResponseCodec('tcp', 'jsonrpc'));
    }

    public function testGetReturnsNullWhenNoMatch(): void
    {
        $codec = $this->createMock(CodecInterface::class);
        $codec->method('supports')->willReturn(false);

        $registry = new CodecRegistry([$codec]);

        $this->assertNull($registry->getRequestCodec('http', 'jsonrpc'));
        $this->assertNull($registry->getRequestCodec('tcp', 'hessian'));
    }

    public function testRegisterAddsCodec(): void
    {
        $httpCodec = $this->createMock(CodecInterface::class);
        $httpCodec->method('supports')
            ->willReturnCallback(fn (string $p, string $s) => $p === 'http' && $s === 'jsonrpc');

        $registry = (new CodecRegistry())->register($httpCodec);

        $this->assertSame($httpCodec, $registry->getRequestCodec('http', 'jsonrpc'));
    }

    public function testGetReturnsNullForEmptyRegistry(): void
    {
        $registry = new CodecRegistry();
        $this->assertNull($registry->getRequestCodec('http', 'jsonrpc'));
    }
}
