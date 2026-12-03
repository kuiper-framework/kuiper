<?php

declare(strict_types=1);

namespace kuiper\runtime;

use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

class MiddlewareRequestHandlerTest extends TestCase
{
    public function testHandleDelegatesToMiddlewareProcess(): void
    {
        $recorder = new RecordingMiddleware();
        $response = new Response(200);
        $inner = $this->createStub(RequestHandlerInterface::class);
        $inner->method('handle')->willReturn($response);

        $request = new ServerRequest('POST', 'http://127.0.0.1:9801/rpc');
        $handler = new MiddlewareRequestHandler($recorder, $inner);
        $actual = $handler->handle($request);

        $this->assertSame($response, $actual);
        $this->assertSame($request, $recorder->request, '中间件应当收到原始请求');
        $this->assertSame($inner, $recorder->handler, '中间件应当收到内层 handler');
    }

    public function testMiddlewareExceptionPropagates(): void
    {
        $handler = new MiddlewareRequestHandler(new ThrowingMiddleware(), $this->createStub(RequestHandlerInterface::class));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('boom');
        $handler->handle(new ServerRequest('GET', 'http://localhost/'));
    }
}

class RecordingMiddleware implements MiddlewareInterface
{
    public ?ServerRequestInterface $request = null;

    public ?RequestHandlerInterface $handler = null;

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $this->request = $request;
        $this->handler = $handler;

        return $handler->handle($request);
    }
}

class ThrowingMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        throw new \RuntimeException('boom');
    }
}
