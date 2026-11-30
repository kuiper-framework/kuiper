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

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use kuiper\http\client\HttpClientFactory;
use kuiper\swoole\pool\PoolFactory;
use PHPUnit\Framework\TestCase;

/**
 * HttpClientFactory::create() 的构造行为：请求确实发出、请求头 / body / base_uri
 * 正确，重试与日志中间件被挂载到 handler stack 上。
 *
 * 全部用例都走 Guzzle 的 MockHandler，不发真实网络请求。
 */
class HttpClientFactoryRequestTest extends TestCase
{
    /**
     * @var array<int, array{request: \Psr\Http\Message\RequestInterface, response: \Psr\Http\Message\ResponseInterface|null, error: \Throwable|null, options: array<string, mixed>}>
     */
    private array $history = [];

    private function createFactory(): HttpClientFactory
    {
        return new HttpClientFactory(new PoolFactory(false));
    }

    private MockHandler $mock;

    /**
     * @param array<int, Response|\Throwable> $queue
     */
    private function handlerStack(array $queue): HandlerStack
    {
        $this->mock = new MockHandler($queue);
        $stack = HandlerStack::create($this->mock);
        $stack->push(Middleware::history($this->history));

        return $stack;
    }

    /**
     * Mock 队列里剩余的响应数量：用来判断请求实际被发送了几次.
     */
    private function remainingResponses(): int
    {
        return $this->mock->count();
    }

    public function testRequestIsActuallySentThroughTheConfiguredHandler(): void
    {
        $client = $this->createFactory()->create([
            'handler' => $this->handlerStack([new Response(200, [], 'pong')]),
        ]);

        $response = $client->request('POST', 'https://api.test/ping', ['body' => 'hello']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('pong', (string) $response->getBody());
        $this->assertCount(1, $this->history);
        $this->assertSame('POST', $this->history[0]['request']->getMethod());
        $this->assertSame('https://api.test/ping', (string) $this->history[0]['request']->getUri());
        $this->assertSame('hello', (string) $this->history[0]['request']->getBody());
    }

    public function testDefaultHeadersAreSentWithEveryRequest(): void
    {
        $client = $this->createFactory()->create([
            'handler' => $this->handlerStack([new Response(200)]),
            'headers' => ['X-Token' => 'secret', 'X-App' => 'kuiper'],
        ]);

        $client->request('GET', 'https://api.test/ping');

        $request = $this->history[0]['request'];
        $this->assertSame('secret', $request->getHeaderLine('X-Token'));
        $this->assertSame('kuiper', $request->getHeaderLine('X-App'));
    }

    public function testBaseUriIsPrependedToRelativeUri(): void
    {
        $client = $this->createFactory()->create([
            'handler' => $this->handlerStack([new Response(200)]),
            'base_uri' => 'https://api.test/v1/',
        ]);

        $client->request('GET', 'items');

        $this->assertSame('https://api.test/v1/items', (string) $this->history[0]['request']->getUri());
    }

    public function testTimeoutOptionsArePassedToTheClient(): void
    {
        $client = $this->createFactory()->create([
            'handler' => $this->handlerStack([new Response(200)]),
            'timeout' => 3.5,
            'connect_timeout' => 1.5,
        ]);

        /** @var array<string, mixed> $config */
        $config = $client->getConfig();

        $this->assertSame(3.5, $config['timeout']);
        $this->assertSame(1.5, $config['connect_timeout']);
    }

    public function testCustomMiddlewareIsAppliedToTheRequest(): void
    {
        $seen = [];
        $client = $this->createFactory()->create([
            'handler' => $this->handlerStack([new Response(200)]),
            'middleware' => [
                static function (callable $handler) use (&$seen) {
                    return static function ($request, array $options) use ($handler, &$seen) {
                        $seen[] = 'called';

                        return $handler($request, $options);
                    };
                },
            ],
        ]);

        $client->request('GET', 'https://api.test/ping');

        $this->assertSame(['called'], $seen);
    }

    public function testRetryMiddlewareRetriesOnConnectException(): void
    {
        $client = $this->createFactory()->create([
            'handler' => $this->handlerStack([
                new ConnectException('connection refused', new Request('GET', 'https://api.test/ping')),
                new Response(200, [], 'ok'),
            ]),
            'retry' => 2,
        ]);

        $response = $client->request('GET', 'https://api.test/ping');

        $this->assertSame(200, $response->getStatusCode());
        // 队列被消耗完：连接失败后重试了一次
        $this->assertSame(0, $this->remainingResponses());
    }

    public function testRetryMiddlewareRetriesServerErrorResponses(): void
    {
        $client = $this->createFactory()->create([
            'handler' => $this->handlerStack([
                new Response(500, [], 'boom'),
                new Response(200, [], 'ok'),
            ]),
            'retry' => 2,
        ]);

        $response = $client->request('GET', 'https://api.test/ping');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(0, $this->remainingResponses());
    }

    public function testServerErrorIsNotRetriedWhenRetryIsDisabled(): void
    {
        $client = $this->createFactory()->create([
            'handler' => $this->handlerStack([
                new Response(500, [], 'boom'),
                new Response(200, [], 'ok'),
            ]),
        ]);

        try {
            $client->request('GET', 'https://api.test/ping');
            $this->fail('Expected ServerException');
        } catch (\GuzzleHttp\Exception\ServerException $e) {
            $this->assertSame(500, $e->getResponse()?->getStatusCode());
        }

        $this->assertSame(1, $this->remainingResponses());
    }

    public function testRetryCallbackRetriesOnServerError(): void
    {
        $callback = $this->createFactory()->createRetryCallback(2);
        $request = new Request('GET', 'https://api.test/ping');

        $this->assertTrue($callback(0, $request, new Response(500)));
        $this->assertTrue($callback(1, $request, new Response(503)));
    }

    public function testRetryCallbackDoesNotRetryOnSuccessResponse(): void
    {
        $callback = $this->createFactory()->createRetryCallback(2);
        $request = new Request('GET', 'https://api.test/ping');

        $this->assertFalse($callback(0, $request, new Response(200)));
    }

    public function testRetryCallbackStopsAfterMaxRetries(): void
    {
        $callback = $this->createFactory()->createRetryCallback(1);
        $request = new Request('GET', 'https://api.test/ping');

        $this->assertFalse($callback(1, $request, new Response(500)));
    }

    public function testRetryCallbackRetriesOnConnectException(): void
    {
        $callback = $this->createFactory()->createRetryCallback(2);
        $request = new Request('GET', 'https://api.test/ping');
        $exception = new ConnectException('connection refused', $request);

        $this->assertTrue($callback(0, $request, null, $exception));
    }

    public function testLoggingMiddlewareWritesTheRequestToTheLogger(): void
    {
        $logger = new HttpClientFactoryTestLogger();
        $factory = $this->createFactory();
        $factory->setLogger($logger);

        $client = $factory->create([
            'handler' => $this->handlerStack([new Response(200, [], 'ok')]),
            'logging' => true,
            'log_format' => 'json',
        ]);

        $client->request('GET', 'https://api.test/ping');

        $this->assertNotSame([], $logger->records);
        $this->assertSame('info', $logger->records[0][0]);
    }
}

final class HttpClientFactoryTestLogger extends \Psr\Log\AbstractLogger
{
    /**
     * @var array<int, array{0: mixed, 1: string}>
     */
    public array $records = [];

    /**
     * @param mixed                $level
     * @param array<string, mixed> $context
     */
    public function log($level, $message, array $context = []): void
    {
        $this->records[] = [$level, (string) $message];
    }
}
