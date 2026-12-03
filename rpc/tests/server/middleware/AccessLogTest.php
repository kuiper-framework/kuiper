<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\server\middleware;

use kuiper\rpc\exception\JsonRpcServerException;
use kuiper\rpc\JsonRpcErrorCode;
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

    public function testLogsFailureWithRootCauseTypeAndCode(): void
    {
        $logger = new CollectingLogger();
        $middleware = new AccessLog();
        $middleware->setLogger($logger);

        // 服务端把业务异常包成 JsonRpcServerException（previous 指向原始异常）
        $error = new JsonRpcServerException(
            JsonRpcErrorCode::METHOD_NOT_FOUND,
            'Method UserService::getUser() does not exist',
            new \ReflectionException('Method does not exist')
        );
        $handler = new RecordingHandler(static fn ($request) => new RpcResponse($request, [], $error));

        $middleware->process($this->request, $handler);

        $record = $logger->findByLevel(LogLevel::INFO);
        $this->assertNotNull($record);
        $this->assertFalse($record['context']['success']);
        $this->assertSame(\ReflectionException::class, $record['context']['error_type'], 'error_type 应取根因类型');
        $this->assertSame('Method does not exist', $record['context']['error']);
        $this->assertSame(-32601, $record['context']['error_code']);
    }

    public function testLogsProtocolErrorWithJsonRpcServerExceptionType(): void
    {
        $logger = new CollectingLogger();
        $middleware = new AccessLog();
        $middleware->setLogger($logger);

        // 协议级错误没有 previous：error_type 就是 JsonRpcServerException
        $error = new JsonRpcServerException(JsonRpcErrorCode::INVALID_PARAMS, 'Missing required argument');
        $handler = new RecordingHandler(static fn ($request) => new RpcResponse($request, [], $error));

        $middleware->process($this->request, $handler);

        $record = $logger->findByLevel(LogLevel::INFO);
        $this->assertNotNull($record);
        $this->assertSame('JsonRpcServerException', $record['context']['error_type']);
        $this->assertSame('Missing required argument', $record['context']['error']);
        $this->assertSame(-32602, $record['context']['error_code']);
    }

    public function testExceptionLogIncludesSuccessFlagAndErrorType(): void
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
        $this->assertFalse($record['context']['success'], '异常记录也应带统一的 success 字段');
        $this->assertSame(\RuntimeException::class, $record['context']['error_type']);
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

    public function testSampleRateZeroStillLogsFailures(): void
    {
        $logger = new CollectingLogger();
        $middleware = new AccessLog(null, 0.0);
        $middleware->setLogger($logger);

        // 失败响应不参与采样
        $failingHandler = new RecordingHandler(static fn ($request) => new RpcResponse($request, [], new \RuntimeException('biz error')));
        $middleware->process($this->request, $failingHandler);

        $record = $logger->findByLevel(LogLevel::INFO);
        $this->assertNotNull($record, '采样率为 0 时失败响应仍应记录');
        $this->assertFalse($record['context']['success']);

        // 异常同样不参与采样
        $throwingHandler = new RecordingHandler(static function ($request): RpcResponse {
            throw new \RuntimeException('boom');
        });
        try {
            $middleware->process($this->request, $throwingHandler);
            $this->fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            // 记录后继续向上抛
        }

        $this->assertNotNull($logger->findByLevel(LogLevel::ERROR), '采样率为 0 时异常仍应记录');
    }

    public function testWorksWithoutLogger(): void
    {
        $middleware = new AccessLog();

        $response = $middleware->process($this->request, new RecordingHandler());

        $this->assertSame(['ok' => true], $response->getResult());
    }
}
