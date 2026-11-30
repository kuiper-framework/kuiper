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
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use kuiper\http\client\attribute\HttpClient;
use kuiper\http\client\attribute\GetMapping;
use kuiper\http\client\HttpClientException;
use kuiper\http\client\HttpRpcExecutorFactory;
use kuiper\reflection\ReflectionDocBlockFactory;
use kuiper\serializer\Serializer;
use PHPUnit\Framework\TestCase;

/**
 * HttpRpcExecutorFactory 的错误映射与执行器契约.
 *
 * 全部用 MockHandler，不发真实网络请求。
 */
class HttpRpcExecutorErrorMappingTest extends TestCase
{
    /**
     * @param array<int, Response|\Throwable> $queue
     */
    private function createExecutorFactory(array $queue): HttpRpcExecutorFactory
    {
        $stack = HandlerStack::create(new MockHandler($queue));

        return new HttpRpcExecutorFactory(
            new Client(['handler' => $stack]),
            HttpRpcErrorDemoClient::class,
            new Serializer(),
            ReflectionDocBlockFactory::getInstance()
        );
    }

    public function testConnectExceptionIsMappedToHttpClientException(): void
    {
        $factory = $this->createExecutorFactory([
            new ConnectException('connection refused', new Request('GET', 'https://api.test/items')),
        ]);

        try {
            $factory->invoke('fetch', []);
            $this->fail('Expected HttpClientException');
        } catch (HttpClientException $e) {
            $this->assertStringStartsWith('Failed to connect: ', $e->getMessage());
            $this->assertInstanceOf(ConnectException::class, $e->getPrevious());
        }
    }

    public function testClientErrorIsMappedToHttpClientException(): void
    {
        $factory = $this->createExecutorFactory([new Response(404, [], 'not found')]);

        try {
            $factory->invoke('fetch', []);
            $this->fail('Expected HttpClientException');
        } catch (HttpClientException $e) {
            $this->assertStringStartsWith('HTTP request failed: ', $e->getMessage());
            $this->assertInstanceOf(ClientException::class, $e->getPrevious());
            $this->assertSame(404, $e->getPrevious()?->getResponse()?->getStatusCode());
        }
    }

    public function testServerErrorIsMappedToHttpClientException(): void
    {
        $factory = $this->createExecutorFactory([new Response(503, [], 'unavailable')]);

        try {
            $factory->invoke('fetch', []);
            $this->fail('Expected HttpClientException');
        } catch (HttpClientException $e) {
            $this->assertStringStartsWith('HTTP request failed: ', $e->getMessage());
            $this->assertInstanceOf(ServerException::class, $e->getPrevious());
        }
    }

    public function testExecutorReturnsTheDecodedResult(): void
    {
        $factory = $this->createExecutorFactory([
            new Response(200, ['Content-Type' => 'application/json'], '{"id":1}'),
        ]);

        $executor = $factory->createExecutor(new \stdClass(), 'fetch', []);

        $this->assertSame(['id' => 1], $executor->execute());
    }

    public function testExecutorExecuteAllReturnsASingleElementArray(): void
    {
        $factory = $this->createExecutorFactory([
            new Response(200, ['Content-Type' => 'application/json'], '{"id":1}'),
        ]);

        $executor = $factory->createExecutor(new \stdClass(), 'fetch', []);

        $this->assertSame([['id' => 1]], $executor->executeAll());
    }

    public function testEmptyResponseBodyIsDecodedAsNull(): void
    {
        $factory = $this->createExecutorFactory([new Response(204, [], '')]);

        $executor = $factory->createExecutor(new \stdClass(), 'fetch', []);

        $this->assertNull($executor->execute());
    }

    public function testNonJsonResponseIsReturnedAsRawString(): void
    {
        $factory = $this->createExecutorFactory([
            new Response(200, ['Content-Type' => 'text/plain'], 'plain body'),
        ]);

        $executor = $factory->createExecutor(new \stdClass(), 'fetchText', []);

        $this->assertSame('plain body', $executor->execute());
    }
}

#[HttpClient(url: 'https://api.test')]
interface HttpRpcErrorDemoClient
{
    #[GetMapping('/items')]
    public function fetch(): array;

    #[GetMapping('/text')]
    public function fetchText(): string;
}
