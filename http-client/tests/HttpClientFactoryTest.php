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

namespace kuiper\http\client;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\MessageFormatter;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use kuiper\swoole\logger\CoroutineIdProcessor;
use kuiper\swoole\pool\PoolFactory;
use Monolog\Handler\ErrorLogHandler;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Swoole\Coroutine;

class HttpClientFactoryTest extends TestCase
{
    public function testName(): void
    {
        $logger = new Logger('', [new ErrorLogHandler()], [new CoroutineIdProcessor()]);
        $httpClientFactory = new HttpClientFactory(new PoolFactory());
        $httpClientFactory->setLogger($logger);
        $httpClient = $httpClientFactory->create([
            'logging' => true,
            'log-format' => 'debug',
        ]);
        $response = $httpClient->get('http://baidu.com');
        // print_r($response);
        $this->assertInstanceOf(ResponseInterface::class, $response);
    }

    public function testCoroutine(): void
    {
        $logger = new Logger('', [new ErrorLogHandler()], [new CoroutineIdProcessor()]);
        $httpClientFactory = new HttpClientFactory(new PoolFactory());
        $handlerStack = HandlerStack::create();
        $handlerStack->push(Middleware::log($logger, new MessageFormatter()));

        $tasks = array_fill(0, 3, function () use ($httpClientFactory, $handlerStack) {
            $httpClient = $httpClientFactory->create(['handler' => $handlerStack]);
            $response = $httpClient->get('http://baidu.com');
            // print_r($response);
            self::assertInstanceOf(ResponseInterface::class, $response);
        });
        array_walk($tasks, [Coroutine::class, 'create']);
        $this->assertTrue(true);
    }

    /**
     * 默认路径（未指定 handler）：每个池化连接拥有自己的 handler，
     * 清池后重建的连接拿到全新 handler——被污染的 curl 句柄随之丢弃。
     */
    public function testHandlerCreatedPerConnection(): void
    {
        $poolFactory = new PoolFactory(true);
        $httpClientFactory = new HttpClientFactory($poolFactory);
        $httpClientFactory->create(['timeout' => 5]);

        $pool = $this->onlyPool($poolFactory);
        $first = $pool->take();
        $second = $pool->take();
        self::assertNotSame(
            $first->getConfig('handler'),
            $second->getConfig('handler'),
            '每个池化连接应拥有独立的 handler'
        );

        $pool->reset();

        $third = $pool->take();
        self::assertNotSame($first, $third, 'reset 后应重建连接');
        self::assertNotSame(
            $first->getConfig('handler'),
            $third->getConfig('handler'),
            'reset 后新连接不应复用旧的 handler'
        );
    }

    /**
     * 显式指定 handler：原样使用，不做包装。
     */
    public function testExplicitHandlerUsedAsIs(): void
    {
        $handler = HandlerStack::create(new MockHandler([new Response(200)]));
        $poolFactory = new PoolFactory(true);
        $httpClientFactory = new HttpClientFactory($poolFactory);
        $httpClientFactory->create(['handler' => $handler]);

        $pool = $this->onlyPool($poolFactory);
        self::assertSame($handler, $pool->take()->getConfig('handler'));
    }

    /**
     * push 顺序与原流程一致：factory 中间件（logging、retry）在外层，
     * input middleware 在内层。
     */
    public function testMiddlewareOrderFactoryBeforeInput(): void
    {
        $seq = [];
        $marker = static function (string $name) use (&$seq): callable {
            return static function (callable $handler) use (&$seq, $name): callable {
                return static function ($request, array $options) use ($handler, &$seq, $name) {
                    $seq[] = $name;

                    return $handler($request, $options);
                };
            };
        };

        $poolFactory = new PoolFactory(true);
        $httpClientFactory = new HttpClientFactory($poolFactory);
        $httpClientFactory->create([
            'handler' => HandlerStack::create(new MockHandler([new Response(200)])),
            'retry' => $marker('retry'),
            'middleware' => [$marker('input')],
        ]);

        $pool = $this->onlyPool($poolFactory);
        $pool->take()->get('http://127.0.0.1/a');

        self::assertSame(['retry', 'input'], $seq);
    }

    /**
     * 多 client 的中间件过程：显式 handler 被所有池化连接共享，
     * logging 中间件只挂载一次——每个请求恰好一条日志，
     * 不随连接数翻倍。
     */
    public function testLoggingMiddlewareLogsOncePerRequest(): void
    {
        $logHandler = new TestHandler();
        $poolFactory = new PoolFactory(true);
        $httpClientFactory = new HttpClientFactory($poolFactory);
        $httpClientFactory->setLogger(new Logger('test', [$logHandler]));
        $httpClientFactory->create([
            'handler' => HandlerStack::create(new MockHandler([
                new Response(200),
                new Response(200),
            ])),
            'logging' => true,
        ]);

        $pool = $this->onlyPool($poolFactory);
        $pool->take()->get('http://127.0.0.1/a');
        $pool->take()->get('http://127.0.0.1/b');

        self::assertCount(2, $logHandler->getRecords(), '每个请求恰好一条日志，不随连接数翻倍');
    }

    /**
     * 多 client 的中间件过程：retry 只挂载一次——两次 500 重试后第三次成功，
     * 恰好消耗 3 个 mock 响应；若被重复挂载，重试次数会失控并耗尽队列。
     */
    public function testRetryMiddlewareRetriesConfiguredTimes(): void
    {
        $mock = new MockHandler([
            new Response(500),
            new Response(500),
            new Response(200),
        ]);
        $poolFactory = new PoolFactory(true);
        $httpClientFactory = new HttpClientFactory($poolFactory);
        $httpClientFactory->create([
            'handler' => HandlerStack::create($mock),
            'retry' => 2,
            'http_errors' => false,
        ]);

        $pool = $this->onlyPool($poolFactory);
        $response = $pool->take()->get('http://127.0.0.1/x');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(0, $mock->count(), '恰好重试 2 次，队列无剩余');
    }

    private function onlyPool(PoolFactory $poolFactory): \kuiper\swoole\pool\PoolInterface
    {
        $pools = (new \ReflectionProperty(PoolFactory::class, 'pools'))->getValue($poolFactory);

        return reset($pools);
    }
}
