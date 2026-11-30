<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\transporter;

use kuiper\rpc\transporter\message\HttpTransportRequest;
use kuiper\rpc\transporter\message\TcpTransportRequest;
use kuiper\rpc\transporter\message\TransportRequestInterface;
use PHPUnit\Framework\TestCase;

class TransportRequestTest extends TestCase
{
    public function testHttpTransportRequest(): void
    {
        $request = new HttpTransportRequest(
            'http://127.0.0.1:8080/rpc',
            'POST',
            '{"jsonrpc":"2.0"}',
            ['Content-Type' => 'application/json']
        );

        $this->assertInstanceOf(TransportRequestInterface::class, $request);
        $this->assertEquals('{"jsonrpc":"2.0"}', $request->getContent());
        $this->assertEquals(['Content-Type' => 'application/json'], $request->getMetadata());
        $this->assertEquals('http://127.0.0.1:8080/rpc', $request->getUri());
        $this->assertEquals('POST', $request->getMethod());
        $this->assertEquals('application/json', $request->getHeader('Content-Type'));
    }

    public function testTcpTransportRequest(): void
    {
        $request = new TcpTransportRequest(
            '{"jsonrpc":"2.0"}',
            ['traceId' => 'abc123']
        );

        $this->assertInstanceOf(TransportRequestInterface::class, $request);
        $this->assertEquals('{"jsonrpc":"2.0"}', $request->getContent());
        $this->assertEquals(['traceId' => 'abc123'], $request->getMetadata());
    }

    public function testTcpTransportRequestDefaultMetadata(): void
    {
        $request = new TcpTransportRequest('{"jsonrpc":"2.0"}');
        $this->assertEquals([], $request->getMetadata());
    }
}
