<?php

declare(strict_types=1);

namespace kuiper\http\client\tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use kuiper\http\client\attribute\HttpClient;
use kuiper\http\client\attribute\HttpHeader;
use kuiper\http\client\attribute\PostMapping;
use kuiper\http\client\attribute\QueryParam;
use kuiper\http\client\HttpProxyClientFactory;
use kuiper\reflection\ReflectionDocBlockFactory;
use kuiper\rpc\client\RpcResponseFactoryInterface;
use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\message\RpcResponse;
use kuiper\rpc\message\RpcResponseInterface;
use kuiper\serializer\Serializer;
use PHPUnit\Framework\TestCase;

class HttpProxyClientFactoryTest extends TestCase
{
    public function testCustomResponseParser(): void
    {
        $mock = new MockHandler([new Response(200, [], '{"data":["custom"]}')]);
        $factory = new HttpProxyClientFactory(new Client(['handler' => HandlerStack::create($mock)]), new Serializer());
        $factory->setRpcResponseFactory(new DemoResponseFactory());

        $client = $factory->create(DemoParserClient::class);

        $this->assertSame(['custom'], $client->fetch());
    }

    public function testInvokeBuildsRequestAndDecodesResponse(): void
    {
        $history = [];
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], '{"message":"ok"}'),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        $factory = new HttpProxyClientFactory(
            new Client(['handler' => $stack]),
            new Serializer(),
            ReflectionDocBlockFactory::getInstance()
        );
        $client = $factory->create(DemoHttpClient::class);

        $response = $client->send(42, 'query', new DemoRequest('abc'));

        $this->assertInstanceOf(DemoResponse::class, $response);
        $this->assertSame('ok', $response->message);
        $this->assertCount(1, $history);

        $request = $history[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://api.test/echo/42?q=query', (string) $request->getUri());
        $this->assertSame('{"name":"abc"}', (string) $request->getBody());
    }
}

#[HttpClient(url: 'https://api.test')]
#[HttpHeader('Content-Type', 'application/json')]
interface DemoHttpClient
{
    #[PostMapping('/echo/{id}')]
    public function send(int $id, #[QueryParam('q')] string $query, DemoRequest $request): DemoResponse;
}

class DemoRequest
{
    public function __construct(public string $name)
    {
    }
}

#[HttpClient(url: 'https://api.test', responseParser: DemoResponseFactory::class)]
interface DemoParserClient
{
    #[PostMapping('/fetch')]
    public function fetch(): array;
}

class DemoResponseFactory implements RpcResponseFactoryInterface
{
    public function createResponse(RpcRequestInterface $request, mixed $result): RpcResponseInterface
    {
        // 响应工厂收到的是传输层响应（与 v0.8 的 HttpJsonResponseFactory 契约一致）
        if (!$result instanceof \kuiper\rpc\transporter\message\TransportResponseInterface) {
            throw new \InvalidArgumentException('Expected transport response');
        }
        $data = json_decode($result->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return new RpcResponse($request, [$data['data']]);
    }

    public function createErrorResponse(RpcRequestInterface $request, \Throwable $error): RpcResponseInterface
    {
        return new RpcResponse($request, [], $error);
    }
}

class DemoResponse
{
    public function __construct(public string $message = '')
    {
    }
}
