<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\server\middleware;

use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\RpcResponse;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\server\middleware\AccessLog;
use kuiper\rpc\server\middleware\fixtures\CollectingLogger;
use kuiper\rpc\server\middleware\fixtures\RecordingHandler;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

class AccessLogTest extends TestCase
{
    private RpcRequest $request;

    protected function setUp(): void
    {
        $serviceLocator = new ServiceLocatorImpl('UserService', 'App\\Services', '1.0');
        $rpcMethod = new RpcMethod('UserService', $serviceLocator, 'getUser', []);
        $this->request = new RpcRequest($rpcMethod);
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
        $this->assertSame('UserService', $record['context']['service']);
        $this->assertSame('getUser', $record['context']['method']);
        $this->assertTrue($record['context']['success']);
        $this->assertArrayHasKey('total_duration_ms', $record['context']);
    }

    public function testLogsFailedResponseAsUnsuccessful(): void
    {
        $logger = new CollectingLogger();
        $middleware = new AccessLog();
        $middleware->setLogger($logger);

        $handler = new RecordingHandler(static fn ($request) => new RpcResponse($request, [], new \RuntimeException('biz error')));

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
        $this->assertSame('boom', $record['context']['error']);
        $this->assertSame('UserService', $record['context']['service']);
    }

    public function testRequestFilterCanSkipLogging(): void
    {
        $logger = new CollectingLogger();
        $middleware = new AccessLog(static fn ($request, $response): bool => false);
        $middleware->setLogger($logger);

        $middleware->process($this->request, new RecordingHandler());

        $this->assertSame([], $logger->getRecords());
    }

    public function testSampleRateZeroSkipsLogging(): void
    {
        $logger = new CollectingLogger();
        $middleware = new AccessLog(null, 0.0);
        $middleware->setLogger($logger);

        $middleware->process($this->request, new RecordingHandler());

        $this->assertSame([], $logger->getRecords());
    }

    public function testWorksWithoutLogger(): void
    {
        $middleware = new AccessLog();

        $response = $middleware->process($this->request, new RecordingHandler());

        $this->assertSame(['ok' => true], $response->getResult());
    }
}
