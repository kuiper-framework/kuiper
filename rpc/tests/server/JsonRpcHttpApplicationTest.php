<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\server;

use kuiper\rpc\server\JsonRpcHttpApplication;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\RequestHandlerInterface;

class JsonRpcHttpApplicationTest extends TestCase
{
    private Psr17Factory $psr17;
    private RequestHandlerInterface $rpcHandler;
    private JsonRpcHttpApplication $app;

    protected function setUp(): void
    {
        $this->psr17 = new Psr17Factory();
        $this->rpcHandler = $this->createMock(RequestHandlerInterface::class);
        $this->app = new JsonRpcHttpApplication($this->rpcHandler, $this->psr17);
    }

    public function testGetHealthCheck(): void
    {
        $response = $this->app->handle(new ServerRequest('GET', 'http://localhost/'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('ok', (string) $response->getBody());
    }

    public function testHeadHealthCheckHasNoBody(): void
    {
        $response = $this->app->handle(new ServerRequest('HEAD', 'http://localhost/health'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('', (string) $response->getBody());
    }

    public function testPostRequestDelegatesToRpcHandler(): void
    {
        $request = new ServerRequest('POST', 'http://localhost/rpc');
        $expected = $this->psr17->createResponse(200);
        $this->rpcHandler->expects($this->once())
            ->method('handle')
            ->with($request)
            ->willReturn($expected);

        $this->assertSame($expected, $this->app->handle($request));
    }

    public function testPostRootStillDelegatesToRpcHandler(): void
    {
        $request = new ServerRequest('POST', 'http://localhost/');
        $expected = $this->psr17->createResponse(200);
        $this->rpcHandler->expects($this->once())
            ->method('handle')
            ->willReturn($expected);

        $this->assertSame($expected, $this->app->handle($request));
    }

    public function testWrongMethodOnHealthOnlyPathReturns405(): void
    {
        $response = $this->app->handle(new ServerRequest('POST', 'http://localhost/status.html'));

        $this->assertSame(405, $response->getStatusCode());
    }

    public function testUnknownPathReturns404(): void
    {
        $response = $this->app->handle(new ServerRequest('GET', 'http://localhost/unknown'));

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testRestrictedRpcPathsRejectOtherPostPaths(): void
    {
        $app = new JsonRpcHttpApplication($this->rpcHandler, $this->psr17, ['/rpc']);

        $response = $app->handle(new ServerRequest('POST', 'http://localhost/other'));

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testRestrictedRpcPathsAllowConfiguredPath(): void
    {
        $app = new JsonRpcHttpApplication($this->rpcHandler, $this->psr17, ['/rpc']);
        $request = new ServerRequest('POST', 'http://localhost/rpc');
        $expected = $this->psr17->createResponse(200);
        $this->rpcHandler->expects($this->once())
            ->method('handle')
            ->willReturn($expected);

        $this->assertSame($expected, $app->handle($request));
    }
}
