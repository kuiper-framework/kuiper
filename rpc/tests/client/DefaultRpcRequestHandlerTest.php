<?php

declare(strict_types=1);

namespace kuiper\rpc\client\tests;

use kuiper\rpc\client\DefaultRpcRequestHandler;
use kuiper\rpc\codec\CodecInterface;
use kuiper\rpc\codec\CodecRegistry;
use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\RpcResponse;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\transporter\Endpoint;
use kuiper\rpc\transporter\message\TransportRequestInterface;
use kuiper\rpc\transporter\message\TransportResponseInterface;
use kuiper\rpc\transporter\TransporterInterface;
use PHPUnit\Framework\TestCase;

class DefaultRpcRequestHandlerTest extends TestCase
{
    public function testHandleUsesCodecAndTransporter(): void
    {
        $serviceLocator = new ServiceLocatorImpl('UserService', 'App\\Services', '1.0');
        $rpcMethod = new RpcMethod('UserService', $serviceLocator, 'getUser', [1]);
        $request = new RpcRequest($rpcMethod, ['serialization' => 'jsonrpc'], new Endpoint('http', 'localhost', 8080));

        $transportRequest = $this->createMock(TransportRequestInterface::class);
        $transportResponse = $this->createMock(TransportResponseInterface::class);
        $response = new RpcResponse($request, ['name' => 'test']);

        $codec = $this->createMock(CodecInterface::class);
        $codec->method('supports')->willReturn(true);
        $codec->expects($this->once())
            ->method('encodeRequest')
            ->with($request)
            ->willReturn($transportRequest);
        $codec->expects($this->once())
            ->method('decodeResponse')
            ->with($transportResponse, $request)
            ->willReturn($response);

        $transporter = $this->createMock(TransporterInterface::class);
        $transporter->expects($this->once())
            ->method('send')
            ->with($transportRequest)
            ->willReturn($transportResponse);

        $handler = new DefaultRpcRequestHandler($transporter, new CodecRegistry([$codec]));
        $result = $handler->handle($request);

        $this->assertSame($response, $result);
    }

    public function testHandleUsesProtocolFromEndpoint(): void
    {
        $serviceLocator = new ServiceLocatorImpl('UserService', 'App\\Services', '1.0');
        $rpcMethod = new RpcMethod('UserService', $serviceLocator, 'getUser', [1]);
        $request = new RpcRequest($rpcMethod, [], new Endpoint('tcp', 'localhost', 9090));

        $transportRequest = $this->createMock(TransportRequestInterface::class);
        $transportResponse = $this->createMock(TransportResponseInterface::class);
        $response = new RpcResponse($request, ['ok' => true]);

        $codec = $this->createMock(CodecInterface::class);
        $codec->method('supports')->willReturn(true);
        $codec->method('encodeRequest')->willReturn($transportRequest);
        $codec->method('decodeResponse')->willReturn($response);

        $transporter = $this->createMock(TransporterInterface::class);
        $transporter->method('send')->willReturn($transportResponse);

        $handler = new DefaultRpcRequestHandler($transporter, new CodecRegistry([$codec]));
        $result = $handler->handle($request);
        $this->assertSame($response, $result);
    }

    public function testHandleThrowsWhenNoCodecFound(): void
    {
        $serviceLocator = new ServiceLocatorImpl('UserService', 'App\\Services', '1.0');
        $rpcMethod = new RpcMethod('UserService', $serviceLocator, 'getUser', [1]);
        $request = new RpcRequest($rpcMethod, ['serialization' => 'unknown'], new Endpoint('http', 'localhost', 8080));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("No request codec found");

        $handler = new DefaultRpcRequestHandler(
            $this->createMock(TransporterInterface::class),
            new CodecRegistry()
        );
        $handler->handle($request);
    }
}
