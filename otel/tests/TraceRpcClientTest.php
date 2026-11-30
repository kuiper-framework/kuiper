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

namespace kuiper\otel\tests;

use kuiper\otel\Telemetry;
use kuiper\otel\TelemetryMetrics;
use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\RpcResponse;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\RpcRequestHandlerInterface;
use kuiper\rpc\transporter\Endpoint;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;

/**
 * RPC 客户端埋点：把 traceparent 写进 RpcRequest 的 attributes.
 *
 * 埋点类在不同版本里位于 otel 包或 rpc 包（依赖去环重构），这里按实际存在的类名解析。
 */
class TraceRpcClientTest extends TestCase
{
    private InMemoryExporter $storage;
    private Telemetry $telemetry;

    protected function setUp(): void
    {
        $this->storage = new InMemoryExporter();
        $provider = TracerProvider::builder()
            ->addSpanProcessor(new SimpleSpanProcessor($this->storage))
            ->build();
        $this->telemetry = new Telemetry(true, $provider, null, null, TraceContextPropagator::getInstance());
        Telemetry::setInstance($this->telemetry);
    }

    protected function tearDown(): void
    {
        Telemetry::setInstance(null);
    }

    public function testWritesTraceparentIntoRequestAttributes(): void
    {
        $captured = null;
        $request = $this->createRequest();

        $this->createMiddleware()->process($request, $this->createHandler(function (RpcRequest $req) use (&$captured) {
            $captured = $req;

            return new RpcResponse($req, ['ok']);
        }));

        $this->assertInstanceOf(RpcRequest::class, $captured);
        $traceparent = $captured->getAttribute('traceparent');
        $this->assertIsString($traceparent);
        $this->assertMatchesRegularExpression(
            '/^00-[0-9a-f]{32}-[0-9a-f]{16}-[0-9a-f]{2}$/',
            $traceparent
        );
    }

    public function testTraceparentPointsToTheClientSpan(): void
    {
        $captured = null;
        $request = $this->createRequest();

        $this->createMiddleware()->process($request, $this->createHandler(function (RpcRequest $req) use (&$captured) {
            $captured = $req;

            return new RpcResponse($req, ['ok']);
        }));

        $spans = $this->storage->getSpans();
        $this->assertCount(1, $spans);
        $traceparent = (string) $captured->getAttribute('traceparent');
        $this->assertStringContainsString($spans[0]->getTraceId(), $traceparent);
        $this->assertStringContainsString($spans[0]->getSpanId(), $traceparent);
    }

    public function testCreatesClientSpanWithRpcAttributes(): void
    {
        $request = $this->createRequest();

        $this->createMiddleware()->process(
            $request,
            $this->createHandler(static fn (RpcRequest $req) => new RpcResponse($req, ['ok']))
        );

        $spans = $this->storage->getSpans();
        $this->assertCount(1, $spans);
        // 客户端与服务端的 shortClassName 已统一为「取末段」：
        // 点号分隔的服务名按最后一个 '.' 分段截断，与 TraceRpcServer 的 span 名一致
        $this->assertSame('IpServant/query', $spans[0]->getName());
        $this->assertSame(SpanKind::KIND_CLIENT, $spans[0]->getKind());

        $attributes = $spans[0]->getAttributes()->toArray();
        $this->assertSame('jsonrpc', $attributes['rpc.system.name']);
        $this->assertSame('winwin.ip.IpServant', $attributes['rpc.service']);
        $this->assertSame('query', $attributes['rpc.method']);
        $this->assertSame('127.0.0.1', $attributes['server.address']);
        $this->assertSame(8000, $attributes['server.port']);
    }

    public function testMarksSpanErrorWhenResponseHasError(): void
    {
        $request = $this->createRequest();
        $error = new \RuntimeException('service unavailable');

        $this->createMiddleware()->process(
            $request,
            $this->createHandler(static fn (RpcRequest $req) => new RpcResponse($req, [], $error))
        );

        $spans = $this->storage->getSpans();
        $this->assertCount(1, $spans);
        $this->assertSame(StatusCode::STATUS_ERROR, $spans[0]->getStatus()->getCode());
        $this->assertSame(\RuntimeException::class, $spans[0]->getAttributes()->toArray()['error.type']);
    }

    public function testMarksSpanErrorWhenHandlerThrows(): void
    {
        $request = $this->createRequest();

        try {
            $this->createMiddleware()->process($request, $this->createHandler(static function (): RpcResponse {
                throw new \DomainException('boom');
            }));
            $this->fail('exception should be rethrown');
        } catch (\DomainException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $spans = $this->storage->getSpans();
        $this->assertCount(1, $spans);
        $this->assertSame(StatusCode::STATUS_ERROR, $spans[0]->getStatus()->getCode());
    }

    public function testDisabledTelemetryPassesThroughWithoutTraceparent(): void
    {
        $disabled = new Telemetry(false, null, null, null, TraceContextPropagator::getInstance());
        Telemetry::setInstance($disabled);

        $captured = null;
        $request = $this->createRequest();
        $response = new RpcResponse($request, ['ok']);

        $result = $this->createMiddleware()->process($request, $this->createHandler(function (RpcRequest $req) use (&$captured) {
            $captured = $req;

            return new RpcResponse($req, ['ok']);
        }));

        $this->assertSame($response->getResult(), $result->getResult());
        $this->assertInstanceOf(RpcRequest::class, $captured);
        $this->assertNull($captured->getAttribute('traceparent'));
        $this->assertEmpty($this->storage->getSpans());
    }

    private function createRequest(): RpcRequest
    {
        $serviceLocator = new ServiceLocatorImpl('winwin.ip.IpServant', 'winwin', '1.0');
        $rpcMethod = new RpcMethod('winwin.ip.IpServant', $serviceLocator, 'query', ['8.8.8.8']);

        return new RpcRequest($rpcMethod, [], new Endpoint('http', '127.0.0.1', 8000));
    }

    private function createHandler(\Closure $callback): RpcRequestHandlerInterface
    {
        return new class($callback) implements RpcRequestHandlerInterface {
            public function __construct(private readonly \Closure $callback)
            {
            }

            public function handle(\kuiper\rpc\message\RpcRequestInterface $request): \kuiper\rpc\message\RpcResponseInterface
            {
                return ($this->callback)($request);
            }
        };
    }

    private function createMiddleware(): object
    {
        $class = self::resolveMiddlewareClass();
        $metrics = new TelemetryMetrics($this->telemetry);

        return new $class($this->telemetry, $metrics);
    }

    /**
     * 埋点类在重构前后位于不同的包，这里按实际存在的类名解析.
     */
    private static function resolveMiddlewareClass(): string
    {
        foreach (['kuiper\\otel\\middleware\\TraceRpcClient', 'kuiper\\rpc\\otel\\TraceRpcClient'] as $candidate) {
            if (class_exists($candidate)) {
                return $candidate;
            }
        }

        self::markTestSkipped('找不到 TraceRpcClient 埋点类');
    }
}
