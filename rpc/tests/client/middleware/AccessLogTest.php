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

namespace kuiper\rpc\tests\client\middleware;

use kuiper\rpc\client\middleware\AccessLog;
use kuiper\rpc\client\middleware\fixtures\CollectingLogger;
use kuiper\rpc\client\middleware\fixtures\RecordingHandler;
use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\RpcResponse;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\transporter\Endpoint;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

/**
 * 客户端 AccessLog 中间件：记录请求开始、耗时与结果.
 */
class AccessLogTest extends TestCase
{
    private RpcRequest $request;

    protected function setUp(): void
    {
        $serviceLocator = new ServiceLocatorImpl('UserService', 'App\\Services', '1.0');
        $rpcMethod = new RpcMethod('UserService', $serviceLocator, 'getUser', []);
        $this->request = new RpcRequest($rpcMethod, [], new Endpoint('http', '10.0.0.1', 8080, path: '/rpc'));
    }

    public function testLogsRequestOnSuccess(): void
    {
        $logger = new CollectingLogger();
        $middleware = new AccessLog();
        $middleware->setLogger($logger);

        $response = $middleware->process($this->request, new RecordingHandler());

        $this->assertSame(['ok' => true], $response->getResult());

        $record = $logger->findByLevel(LogLevel::INFO);
        $this->assertNotNull($record);
        $this->assertSame('rpc request', $record['message']);
        $this->assertSame('10.0.0.1:8080', $record['context']['endpoint']);
        $this->assertSame('UserService', $record['context']['service']);
        $this->assertSame('getUser', $record['context']['method']);
        $this->assertTrue($record['context']['success']);
        $this->assertIsFloat($record['context']['total_duration_ms']);
        $this->assertGreaterThanOrEqual(0.0, $record['context']['total_duration_ms']);
    }

    public function testLogsUnknownEndpointWhenRequestHasNone(): void
    {
        $logger = new CollectingLogger();
        $middleware = new AccessLog();
        $middleware->setLogger($logger);

        $serviceLocator = new ServiceLocatorImpl('UserService', 'App\\Services', '1.0');
        $request = new RpcRequest(new RpcMethod('UserService', $serviceLocator, 'getUser', []));

        $middleware->process($request, new RecordingHandler());

        $record = $logger->findByLevel(LogLevel::INFO);
        $this->assertNotNull($record);
        $this->assertSame('unknown', $record['context']['endpoint']);
    }

    public function testLogsUnsuccessfulWhenResponseCarriesError(): void
    {
        $logger = new CollectingLogger();
        $middleware = new AccessLog();
        $middleware->setLogger($logger);

        $handler = new RecordingHandler(
            static fn ($request) => new RpcResponse($request, [], new \RuntimeException('biz error'))
        );

        $middleware->process($this->request, $handler);

        $record = $logger->findByLevel(LogLevel::INFO);
        $this->assertNotNull($record);
        $this->assertFalse($record['context']['success']);
    }

    public function testLogsAndRethrowsOnError(): void
    {
        $logger = new CollectingLogger();
        $middleware = new AccessLog();
        $middleware->setLogger($logger);

        $handler = new RecordingHandler(static function ($request): RpcResponse {
            throw new \RuntimeException('boom');
        });

        try {
            $middleware->process($this->request, $handler);
            $this->fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $record = $logger->findByLevel(LogLevel::ERROR);
        $this->assertNotNull($record);
        $this->assertSame('rpc request failed', $record['message']);
        $this->assertSame('boom', $record['context']['error']);
        $this->assertSame('UserService', $record['context']['service']);
        $this->assertSame('getUser', $record['context']['method']);
    }

    public function testWithoutLoggerDoesNotFail(): void
    {
        $middleware = new AccessLog();

        $response = $middleware->process($this->request, new RecordingHandler());

        $this->assertSame(['ok' => true], $response->getResult());
    }
}
