<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\server;

use kuiper\rpc\codec\CodecRegistry;
use kuiper\rpc\codec\HttpJsonRpcCodec;
use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\server\DefaultRpcServerResponseFactory;
use kuiper\rpc\server\InMemoryServiceRegistry;
use kuiper\rpc\server\JsonRpcHttpRequestHandler;
use kuiper\rpc\server\RpcServer;
use kuiper\rpc\server\RpcServerRpcRequestHandler;
use kuiper\rpc\transporter\message\TransportRequestInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;

class JsonRpcHttpRequestHandlerTest extends TestCase
{
    private JsonRpcHttpRequestHandler $handler;
    private Psr17Factory $psr17;

    protected function setUp(): void
    {
        $registry = new InMemoryServiceRegistry();
        $registry->register('demo.DemoService', new class {
            public function hello(string $name): string
            {
                return 'Hello, '.$name;
            }
        });

        $rpcServer = new RpcServer(
            new CodecRegistry([new HttpJsonRpcCodec()]),
            new RpcServerRpcRequestHandler($registry, new DefaultRpcServerResponseFactory())
        );

        $this->psr17 = new Psr17Factory();
        $this->handler = new JsonRpcHttpRequestHandler($rpcServer, $this->psr17);
    }

    public function testHandlesJsonRpcRequest(): void
    {
        $request = $this->createRequest('{"jsonrpc":"2.0","method":"demo.DemoService.hello","params":{"name":"Kuiper"},"id":1}');

        $response = $this->handler->handle($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/json', $response->getHeaderLine('Content-Type'));
        $data = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('2.0', $data['jsonrpc']);
        $this->assertSame(['Hello, Kuiper'], $data['result']);
        $this->assertSame(1, $data['id']);
    }

    public function testUnknownServiceReturnsJsonRpcError(): void
    {
        $request = $this->createRequest('{"jsonrpc":"2.0","method":"unknown.Service.hello","params":{},"id":1}');

        $response = $this->handler->handle($request);

        $data = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('error', $data);
        $this->assertSame(-32601, $data['error']['code']);
    }

    public function testMalformedJsonReturnsParseError(): void
    {
        $request = $this->createRequest('not-json');

        $response = $this->handler->handle($request);

        // 默认保持 v0.9 行为：错误也在 HTTP 200 的响应体里
        $this->assertSame(200, $response->getStatusCode());
        $data = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(-32700, $data['error']['code']);
        $this->assertNull($data['id']);
    }

    public function testInvalidRequestStructureReturnsInvalidRequest(): void
    {
        $response = $this->handler->handle($this->createRequest('{"foo":"bar"}'));

        $this->assertSame(200, $response->getStatusCode());
        $data = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(-32600, $data['error']['code']);
    }

    public function testUnexpectedServerErrorReturnsInternalError(): void
    {
        $codec = new class extends HttpJsonRpcCodec {
            public function decodeRequest(TransportRequestInterface $message): RpcRequestInterface
            {
                throw new \RuntimeException('boom');
            }
        };
        $rpcServer = new RpcServer(
            new CodecRegistry([$codec]),
            new RpcServerRpcRequestHandler(new InMemoryServiceRegistry(), new DefaultRpcServerResponseFactory())
        );
        $handler = new JsonRpcHttpRequestHandler($rpcServer, $this->psr17);

        $response = $handler->handle($this->createRequest('{}'));

        $this->assertSame(200, $response->getStatusCode());
        $data = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(-32603, $data['error']['code']);
        $this->assertSame('Internal error', $data['error']['message']);
    }

    public function testLegacyModeReturns400ForMalformedJson(): void
    {
        $handler = $this->createLegacyHandler();

        $response = $handler->handle($this->createRequest('not-json'));

        $this->assertSame(400, $response->getStatusCode());
        $data = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(-32700, $data['error']['code']);
    }

    public function testLegacyModeReturns400ForInvalidRequestStructure(): void
    {
        $handler = $this->createLegacyHandler();

        $response = $handler->handle($this->createRequest('{"foo":"bar"}'));

        $this->assertSame(400, $response->getStatusCode());
    }

    public function testLegacyModeReturns500ForUnexpectedServerError(): void
    {
        $codec = new class extends HttpJsonRpcCodec {
            public function decodeRequest(TransportRequestInterface $message): RpcRequestInterface
            {
                throw new \RuntimeException('boom');
            }
        };
        $rpcServer = new RpcServer(
            new CodecRegistry([$codec]),
            new RpcServerRpcRequestHandler(new InMemoryServiceRegistry(), new DefaultRpcServerResponseFactory())
        );
        $handler = new JsonRpcHttpRequestHandler($rpcServer, $this->psr17, null, true);

        $response = $handler->handle($this->createRequest('{}'));

        $this->assertSame(500, $response->getStatusCode());
    }

    private function createLegacyHandler(): JsonRpcHttpRequestHandler
    {
        $registry = new InMemoryServiceRegistry();
        $rpcServer = new RpcServer(
            new CodecRegistry([new HttpJsonRpcCodec()]),
            new RpcServerRpcRequestHandler($registry, new DefaultRpcServerResponseFactory())
        );

        return new JsonRpcHttpRequestHandler($rpcServer, $this->psr17, null, true);
    }

    private function createRequest(string $body): ServerRequest
    {
        return (new ServerRequest('POST', 'http://localhost/rpc'))
            ->withHeader('Content-Type', 'application/json')
            ->withBody($this->psr17->createStream($body));
    }
}
