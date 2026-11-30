<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\transporter;

use kuiper\rpc\transporter\message\HttpTransportResponse;
use kuiper\rpc\transporter\message\TcpTransportResponse;
use kuiper\rpc\transporter\message\TransportResponseInterface;
use PHPUnit\Framework\TestCase;

class TransportResponseTest extends TestCase
{
    public function testHttpTransportResponse(): void
    {
        $response = new HttpTransportResponse(
            200,
            '{"jsonrpc":"2.0","result":{"id":1}}',
            ['Content-Type' => 'application/json']
        );

        $this->assertInstanceOf(TransportResponseInterface::class, $response);
        $this->assertEquals('{"jsonrpc":"2.0","result":{"id":1}}', $response->getContent());
        $this->assertEquals(['Content-Type' => 'application/json'], $response->getMetadata());
        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals(['Content-Type' => 'application/json'], $response->getHeaders());
    }

    public function testTcpTransportResponse(): void
    {
        $response = new TcpTransportResponse(
            '{"jsonrpc":"2.0","result":{"id":1}}',
            ['traceId' => 'abc123']
        );

        $this->assertInstanceOf(TransportResponseInterface::class, $response);
        $this->assertEquals('{"jsonrpc":"2.0","result":{"id":1}}', $response->getContent());
        $this->assertEquals(['traceId' => 'abc123'], $response->getMetadata());
    }

    public function testTcpTransportResponseDefaultMetadata(): void
    {
        $response = new TcpTransportResponse('{"jsonrpc":"2.0"}');
        $this->assertEquals([], $response->getMetadata());
    }
}
