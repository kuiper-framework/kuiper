<?php

declare(strict_types=1);

namespace kuiper\runtime\tests;

use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use kuiper\runtime\MappedRequestHandler;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class MappedRequestHandlerTest extends TestCase
{
    public function testPathPrefixMatching(): void
    {
        $matcher = MappedRequestHandler::byPathPrefix('/rpc');

        $this->assertTrue($matcher(new ServerRequest('POST', 'http://localhost/rpc')));
        $this->assertTrue($matcher(new ServerRequest('POST', 'http://localhost/rpc/')));
        $this->assertTrue($matcher(new ServerRequest('POST', 'http://localhost/rpc/status.html')));
        $this->assertFalse($matcher(new ServerRequest('POST', 'http://localhost/rpcs')));
        $this->assertFalse($matcher(new ServerRequest('POST', 'http://localhost/mail/rpc')));
    }

    public function testEmptyOrRootPrefixMatchesAll(): void
    {
        foreach (['', '/'] as $prefix) {
            $matcher = MappedRequestHandler::byPathPrefix($prefix);
            $this->assertTrue($matcher(new ServerRequest('GET', 'http://localhost/')));
            $this->assertTrue($matcher(new ServerRequest('GET', 'http://localhost/mail/list')));
        }
    }

    public function testPortMatchingUsesServerPortWhenUriHasNoPort(): void
    {
        $matcher = MappedRequestHandler::byPort(8081);

        $this->assertTrue($matcher(new ServerRequest('POST', 'http://localhost:8081/rpc')));
        $this->assertTrue($matcher(new ServerRequest('POST', 'http://localhost/rpc', [], null, '1.1', ['SERVER_PORT' => '8081'])));
        $this->assertFalse($matcher(new ServerRequest('POST', 'http://localhost:8080/rpc')));
    }

    public function testHandleDispatchesByPathThenPortThenFallback(): void
    {
        $rpc = $this->handler('rpc');
        $fallback = $this->handler('web');

        $handler = new MappedRequestHandler($fallback, [
            [MappedRequestHandler::byPathPrefix('/rpc'), $rpc],
        ]);

        $this->assertSame('rpc', (string) $handler->handle(new ServerRequest('POST', 'http://localhost/rpc'))->getBody());
        $this->assertSame('web', (string) $handler->handle(new ServerRequest('GET', 'http://localhost/mail'))->getBody());
    }

    private function handler(string $body): RequestHandlerInterface
    {
        return new class($body) implements RequestHandlerInterface {
            public function __construct(private readonly string $body)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200, [], $this->body);
            }
        };
    }
}
