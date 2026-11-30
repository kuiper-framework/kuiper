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

namespace kuiper\otel\test;

use kuiper\otel\Telemetry;
use kuiper\otel\TelemetryMetrics;
use kuiper\otel\middleware\TraceRpcServer;
use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\RpcResponse;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\RpcRequestHandlerInterface;
use kuiper\rpc\transporter\Endpoint;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;

class TraceRpcServerTest extends TestCase
{
    private InMemoryExporter $storage;
    private Telemetry $telemetry;
    private TraceRpcServer $middleware;

    protected function setUp(): void
    {
        $this->storage = new InMemoryExporter();
        $provider = TracerProvider::builder()
            ->addSpanProcessor(new SimpleSpanProcessor($this->storage))
            ->build();
        $this->telemetry = new Telemetry(true, $provider, null, null, TraceContextPropagator::getInstance());
        Telemetry::setInstance($this->telemetry);
        $this->middleware = new TraceRpcServer($this->telemetry, new TelemetryMetrics($this->telemetry));
    }

    protected function tearDown(): void
    {
        Telemetry::setInstance(null);
    }

    private function createRequest(array $attributes = []): RpcRequest
    {
        $serviceLocator = new ServiceLocatorImpl('winwin.ip.IpServant', 'winwin', '1.0');
        $rpcMethod = new RpcMethod('winwin.ip.IpServant', $serviceLocator, 'query', ['8.8.8.8']);
        $request = new RpcRequest($rpcMethod, [], new Endpoint('http', '127.0.0.1', 8000));
        foreach ($attributes as $name => $value) {
            $request = $request->withAttribute($name, $value);
        }

        return $request;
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

    public function testCreatesServerSpanAndContinuesUpstreamTrace(): void
    {
        // 客户端 TraceRpcClient 把 traceparent 写进 attribute（codec 桥接自 HTTP header）
        $traceId = '11111111111111111111111111111111';
        $spanId = '2222222222222222';
        $request = $this->createRequest([
            'traceparent' => sprintf('00-%s-%s-01', $traceId, $spanId),
        ]);
        $response = new RpcResponse($request, [['country' => 'US']]);

        $result = $this->middleware->process($request, $this->createHandler(static fn () => $response));

        $this->assertSame($response, $result);
        $spans = $this->storage->getSpans();
        $this->assertCount(1, $spans);

        $span = $spans[0];
        $this->assertSame('IpServant/query', $span->getName());
        // 提取上游上下文：SERVER span 与客户端 CLIENT span 同一条 trace
        $this->assertSame($traceId, $span->getTraceId());
        $attributes = $span->getAttributes()->toArray();
        $this->assertSame('jsonrpc', $attributes['rpc.system.name']);
        $this->assertSame('winwin.ip.IpServant', $attributes['rpc.service']);
        $this->assertSame('query', $attributes['rpc.method']);
    }

    public function testRootSpanWithoutUpstreamHeader(): void
    {
        $this->middleware->process(
            $this->createRequest(),
            $this->createHandler(static fn (RpcRequest $request) => new RpcResponse($request, []))
        );

        $spans = $this->storage->getSpans();
        $this->assertCount(1, $spans);
        $this->assertSame('IpServant/query', $spans[0]->getName());
        $this->assertSame(32, strlen($spans[0]->getTraceId()));
    }

    public function testMarksSpanErrorWhenResponseHasError(): void
    {
        $request = $this->createRequest();
        $error = new \RuntimeException('service unavailable');
        $this->middleware->process(
            $request,
            $this->createHandler(static fn () => new RpcResponse($request, [], $error))
        );

        $spans = $this->storage->getSpans();
        $this->assertCount(1, $spans);
        $this->assertSame(StatusCode::STATUS_ERROR, $spans[0]->getStatus()->getCode());
        $attributes = $spans[0]->getAttributes()->toArray();
        $this->assertSame(\RuntimeException::class, $attributes['error.type']);
    }

    public function testMarksSpanErrorWhenHandlerThrows(): void
    {
        $request = $this->createRequest();
        try {
            $this->middleware->process(
                $request,
                $this->createHandler(static function () {
                    throw new \DomainException('boom');
                })
            );
            $this->fail('exception should be rethrown');
        } catch (\DomainException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $spans = $this->storage->getSpans();
        $this->assertCount(1, $spans);
        $this->assertSame(StatusCode::STATUS_ERROR, $spans[0]->getStatus()->getCode());
    }

    public function testDisabledTelemetryPassesThrough(): void
    {
        Telemetry::setInstance(new Telemetry(false, null, null, null, TraceContextPropagator::getInstance()));
        $middleware = new TraceRpcServer(Telemetry::getInstance(), new TelemetryMetrics(Telemetry::getInstance()));

        $request = $this->createRequest();
        $response = new RpcResponse($request, ['ok']);
        $result = $middleware->process($request, $this->createHandler(static fn () => $response));

        $this->assertSame($response, $result);
        $this->assertEmpty($this->storage->getSpans());
    }
}
