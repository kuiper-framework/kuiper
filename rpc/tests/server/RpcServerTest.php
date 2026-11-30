<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\server;

use kuiper\rpc\codec\CodecRegistry;
use kuiper\rpc\codec\HttpJsonRpcCodec;
use kuiper\rpc\exception\UnsupportedTransportException;
use kuiper\rpc\message\RpcResponse;
use kuiper\rpc\server\RpcServer;
use kuiper\rpc\server\ServerRequestHandlerInterface;
use kuiper\rpc\transporter\message\HttpTransportRequest;
use kuiper\rpc\transporter\message\TransportRequestInterface;
use PHPUnit\Framework\TestCase;

class RpcServerTest extends TestCase
{
    public function testHandlesHttpTransportRequest(): void
    {
        $handler = $this->createMock(ServerRequestHandlerInterface::class);
        $handler->method('handle')->willReturnCallback(
            static fn ($request) => new RpcResponse($request, ['hello'])
        );
        $server = new RpcServer(new CodecRegistry([new HttpJsonRpcCodec()]), $handler);

        $response = $server->handle(new HttpTransportRequest(
            'http://localhost/',
            'POST',
            '{"jsonrpc":"2.0","method":"TestService.hello","params":[],"id":1}',
            []
        ));

        $data = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['hello'], $data['result']);
        $this->assertSame(1, $data['id']);
    }

    public function testUnknownTransportRequestThrows(): void
    {
        $handler = $this->createMock(ServerRequestHandlerInterface::class);
        $server = new RpcServer(new CodecRegistry([new HttpJsonRpcCodec()]), $handler);

        $this->expectException(UnsupportedTransportException::class);
        $server->handle($this->createMock(TransportRequestInterface::class));
    }

    public function testMissingCodecThrows(): void
    {
        $handler = $this->createMock(ServerRequestHandlerInterface::class);
        $server = new RpcServer(new CodecRegistry(), $handler);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No codec found');
        $server->handle(new HttpTransportRequest('http://localhost/', 'POST', '{}', []));
    }
}
