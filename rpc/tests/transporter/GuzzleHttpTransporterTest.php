<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\transporter;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use kuiper\rpc\exception\ConnectionException;
use kuiper\rpc\transporter\GuzzleHttpTransporter;
use kuiper\rpc\transporter\message\HttpTransportRequest;
use kuiper\rpc\transporter\message\HttpTransportResponse;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class GuzzleHttpTransporterTest extends TestCase
{
    private GuzzleHttpTransporter $transporter;
    private ClientInterface&MockObject $httpClient;

    protected function setUp(): void
    {
        $this->httpClient = $this->createMock(ClientInterface::class);
        $this->transporter = new GuzzleHttpTransporter($this->httpClient);
    }

    public function testSendSuccess(): void
    {
        $request = new HttpTransportRequest(
            'http://127.0.0.1:8080/rpc',
            'POST',
            '{"jsonrpc":"2.0","method":"test.echo","params":[],"id":1}',
            ['Content-Type' => 'application/json']
        );

        $this->httpClient->expects($this->once())
            ->method('send')
            ->willReturn(new Response(200, [], '{"jsonrpc":"2.0","result":{"message":"ok"},"id":1}'));

        $response = $this->transporter->send($request);

        $this->assertInstanceOf(HttpTransportResponse::class, $response);
        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals('{"jsonrpc":"2.0","result":{"message":"ok"},"id":1}', $response->getContent());
    }

    public function testSendConnectionError(): void
    {
        $request = new HttpTransportRequest(
            'http://127.0.0.1:8080/rpc',
            'POST',
            '{"jsonrpc":"2.0","method":"test.echo","params":[],"id":1}',
            ['Content-Type' => 'application/json']
        );

        $this->httpClient->expects($this->once())
            ->method('send')
            ->willThrowException(new ConnectException('Connection refused', new Request('POST', 'http://127.0.0.1:8080')));

        $this->expectException(ConnectionException::class);
        $this->transporter->send($request);
    }

    public function testSendRequestError(): void
    {
        $request = new HttpTransportRequest(
            'http://127.0.0.1:8080/rpc',
            'POST',
            '{"jsonrpc":"2.0","method":"test.echo","params":[],"id":1}',
            ['Content-Type' => 'application/json']
        );

        $errorResponse = new Response(500, [], '{"error":"internal error"}');
        $this->httpClient->expects($this->once())
            ->method('send')
            ->willThrowException(new RequestException('Server error', new Request('POST', 'http://127.0.0.1:8080'), $errorResponse));

        $this->expectException(\kuiper\rpc\exception\RequestException::class);
        $this->transporter->send($request);
    }

    public function testSendInvalidRequestThrows(): void
    {
        $request = $this->createMock(\kuiper\rpc\transporter\message\TransportRequestInterface::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->transporter->send($request);
    }

    public function testCloseDoesNothing(): void
    {
        $this->transporter->close();
        $this->assertTrue(true);
    }
}
