<?php

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace kuiper\http\client\tests\client;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use kuiper\http\client\attribute\HttpClient;
use kuiper\http\client\attribute\HttpHeader;
use kuiper\http\client\attribute\GetMapping;
use kuiper\http\client\attribute\PostMapping;
use kuiper\http\client\attribute\QueryParam;
use kuiper\http\client\HttpProxyClientFactory;
use kuiper\reflection\ReflectionDocBlockFactory;
use kuiper\serializer\Serializer;
use PHPUnit\Framework\TestCase;

/**
 * HttpProxyClientFactory 生成的代理：接口方法调用 → HTTP 请求.
 *
 * 全部用 MockHandler，不发真实网络请求。
 */
class HttpProxyClientFactoryRequestTest extends TestCase
{
    /**
     * @var array<int, array{request: \Psr\Http\Message\RequestInterface, response: \Psr\Http\Message\ResponseInterface|null, error: \Throwable|null, options: array<string, mixed>}>
     */
    private array $history = [];

    /**
     * @param array<int, Response> $queue
     */
    private function createClient(string $interfaceClass, array $queue = [new Response(200, [], '{}')]): object
    {
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($this->history));

        $factory = new HttpProxyClientFactory(
            new Client(['handler' => $stack]),
            new Serializer(),
            ReflectionDocBlockFactory::getInstance()
        );

        return $factory->create($interfaceClass);
    }

    public function testUrlAndPathAreConcatenatedWithTheMethodPath(): void
    {
        $client = $this->createClient(ProxyUrlDemoClient::class);

        $client->items();

        $this->assertSame('https://api.test/v2/items', (string) $this->history[0]['request']->getUri());
        $this->assertSame('GET', $this->history[0]['request']->getMethod());
    }

    public function testMethodPathIsUsedWhenClientHasNoPathPrefix(): void
    {
        $client = $this->createClient(ProxyPlainUrlDemoClient::class);

        $client->items();

        $this->assertSame('https://plain.test/items', (string) $this->history[0]['request']->getUri());
    }

    public function testInterfaceLevelHeaderIsSent(): void
    {
        $client = $this->createClient(ProxyUrlDemoClient::class);

        $client->items();

        $this->assertSame('kuiper', $this->history[0]['request']->getHeaderLine('X-Client'));
    }

    public function testPathParameterIsSubstitutedIntoTheUrl(): void
    {
        $client = $this->createClient(ProxyUrlDemoClient::class);

        $client->item(42);

        $this->assertSame('https://api.test/v2/items/42', (string) $this->history[0]['request']->getUri());
    }

    public function testMethodLevelHeaderPlaceholderIsReplacedAndNotSentAsQuery(): void
    {
        $client = $this->createClient(ProxyUrlDemoClient::class);

        $client->traced(7, 'abc');

        $request = $this->history[0]['request'];
        $this->assertSame('trace-abc', $request->getHeaderLine('X-Trace'));
        $this->assertSame('https://api.test/v2/traced/7', (string) $request->getUri());
        $this->assertSame('', $request->getUri()->getQuery());
    }

    /**
     * 同一个参数既用于 header 占位符又用于 path 占位符时，两处都必须正确替换.
     */
    public function testSameParameterUsedInHeaderAndPathIsSubstitutedInBothPlaces(): void
    {
        $client = $this->createClient(ProxySharedParameterDemoClient::class);

        $client->item(42);

        $request = $this->history[0]['request'];
        $this->assertSame('item-42', $request->getHeaderLine('X-Item-Id'));
        $this->assertSame('https://api.test/items/42', (string) $request->getUri());
        // 被占位符消费的参数不应再作为查询参数发送
        $this->assertSame('', $request->getUri()->getQuery());
    }

    /**
     * 占位符引用不存在的参数时，异常消息必须带上方法名.
     */
    public function testMissingParameterErrorMessageContainsTheMethodName(): void
    {
        $client = $this->createClient(ProxyMissingParameterDemoClient::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('has no parameter $missing');
        $this->expectExceptionMessage('ProxyMissingParameterDemoClient::broken');

        $client->broken();
    }

    public function testQueryParametersAreAppendedToTheUrl(): void
    {
        $client = $this->createClient(ProxyUrlDemoClient::class);

        $client->search('kuiper', 2);

        $request = $this->history[0]['request'];
        $this->assertSame('q=kuiper&page=2', $request->getUri()->getQuery());
    }

    public function testGetRequestDoesNotCarryABody(): void
    {
        $client = $this->createClient(ProxyUrlDemoClient::class);

        $client->items();

        $this->assertSame('', (string) $this->history[0]['request']->getBody());
    }

    public function testPostWithJsonContentTypeSendsJsonBody(): void
    {
        $client = $this->createClient(ProxyUrlDemoClient::class, [new Response(200, [], '{"ok":true}')]);

        $result = $client->create(new ProxyDemoItem('abc'));

        $request = $this->history[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
        $this->assertSame('{"name":"abc"}', (string) $request->getBody());
        $this->assertSame(['ok' => true], $result);
    }

    public function testMethodWithoutRequestMappingIsRejected(): void
    {
        $client = $this->createClient(ProxyMissingMappingDemoClient::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('is missing a request mapping attribute');

        $client->broken();
    }
}

class ProxyDemoItem
{
    public function __construct(public string $name)
    {
    }
}

#[HttpClient(url: 'https://api.test', path: '/v2')]
#[HttpHeader('X-Client', 'kuiper')]
interface ProxyUrlDemoClient
{
    #[GetMapping('/items')]
    public function items(): array;

    #[GetMapping('/items/{id}')]
    public function item(int $id): array;

    #[GetMapping('/traced/{id}')]
    #[HttpHeader('X-Trace', 'trace-{trace}')]
    public function traced(int $id, string $trace): array;

    #[GetMapping('/search')]
    public function search(#[QueryParam('q')] string $query, #[QueryParam('page')] int $page): array;

    #[PostMapping('/items')]
    #[HttpHeader('Content-Type', 'application/json')]
    public function create(ProxyDemoItem $item): array;
}

#[HttpClient(url: 'https://plain.test')]
interface ProxyPlainUrlDemoClient
{
    #[GetMapping('/items')]
    public function items(): array;
}

#[HttpClient(url: 'https://api.test')]
interface ProxySharedParameterDemoClient
{
    #[GetMapping('/items/{id}')]
    #[HttpHeader('X-Item-Id', 'item-{id}')]
    public function item(int $id): array;
}

#[HttpClient(url: 'https://api.test')]
interface ProxyMissingParameterDemoClient
{
    #[GetMapping('/broken/{missing}')]
    public function broken(): array;
}

#[HttpClient(url: 'https://api.test')]
interface ProxyMissingMappingDemoClient
{
    public function broken(): array;
}
