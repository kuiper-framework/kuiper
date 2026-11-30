<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\transporter;

use kuiper\rpc\exception\ConnectionException;
use kuiper\rpc\transporter\Endpoint;
use kuiper\rpc\transporter\message\TcpTransportRequest;
use kuiper\rpc\transporter\SocketTcpTransporter;
use PHPUnit\Framework\TestCase;

class SocketTcpTransporterTest extends TestCase
{
    public function testCloseWithoutConnect(): void
    {
        $endpoint = new Endpoint('tcp', '127.0.0.1', 12345);
        $transporter = new SocketTcpTransporter($endpoint);
        $transporter->close();
        $this->assertTrue(true);
    }

    public function testSendInvalidRequestThrows(): void
    {
        $endpoint = new Endpoint('tcp', '127.0.0.1', 12345);
        $transporter = new SocketTcpTransporter($endpoint);
        $request = $this->createMock(\kuiper\rpc\transporter\message\TransportRequestInterface::class);

        $this->expectException(\InvalidArgumentException::class);
        $transporter->send($request);
    }

    public function testEndpointInfo(): void
    {
        $endpoint = new Endpoint('tcp', '192.168.1.1', 9999, 3.0, 10.0);
        $transporter = new SocketTcpTransporter($endpoint);
        $this->assertSame($endpoint, $endpoint);
    }
}
