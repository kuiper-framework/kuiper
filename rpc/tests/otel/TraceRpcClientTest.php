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

namespace kuiper\rpc\otel\test;

use kuiper\otel\Telemetry;
use kuiper\otel\TelemetryMetrics;
use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\RpcResponse;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\otel\TraceRpcClient;
use kuiper\rpc\otel\TraceRpcServer;
use kuiper\rpc\RpcRequestHandlerInterface;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;

/**
 * RPC 两端埋点的 span 名必须一致.
 *
 * 客户端的 targetClass 是 PHP 接口名（\ 分隔），服务端是服务定位器名（. 分隔）；
 * 两端统一「取末段」，同一个服务在两端的 span 名才相同。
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

    public function testClientSpanNameUsesTheLastSegmentOfTheServiceName(): void
    {
        $this->clientMiddleware()->process($this->createRequest(), $this->createHandler());

        $spans = $this->storage->getSpans();
        $this->assertCount(1, $spans);
        $this->assertSame('IpServant/query', $spans[0]->getName());
    }

    /**
     * 同一个服务名在客户端与服务端必须得到相同的 span 名.
     */
    public function testClientAndServerSpanNamesMatchForTheSameService(): void
    {
        $request = $this->createRequest();

        $this->clientMiddleware()->process($request, $this->createHandler());
        $clientSpanName = $this->storage->getSpans()[0]->getName();

        [$serverStorage, $serverTelemetry] = $this->createTelemetry();
        (new TraceRpcServer($serverTelemetry, new TelemetryMetrics($serverTelemetry)))
            ->process($request, $this->createHandler());
        $serverSpanName = $serverStorage->getSpans()[0]->getName();

        $this->assertSame($serverSpanName, $clientSpanName);
    }

    /**
     * PHP 接口名（\ 分隔）仍然按最后一个命名空间分段截断.
     */
    public function testClientSpanNameTruncatesThePhpNamespace(): void
    {
        $serviceLocator = new ServiceLocatorImpl('Greeter', 'demo', '1.0');
        $rpcMethod = new RpcMethod('Kuiper\\Demo\\GreeterProxy', $serviceLocator, 'query', []);
        $request = new RpcRequest($rpcMethod, []);

        $this->clientMiddleware()->process($request, $this->createHandler());

        $spans = $this->storage->getSpans();
        $this->assertCount(1, $spans);
        $this->assertSame('GreeterProxy/query', $spans[0]->getName());
    }

    private function createRequest(): RpcRequest
    {
        $serviceLocator = new ServiceLocatorImpl('winwin.ip.IpServant', 'winwin', '1.0');
        $rpcMethod = new RpcMethod('winwin.ip.IpServant', $serviceLocator, 'query', ['8.8.8.8']);

        return new RpcRequest($rpcMethod, []);
    }

    private function createHandler(): RpcRequestHandlerInterface
    {
        return new class implements RpcRequestHandlerInterface {
            public function handle(\kuiper\rpc\message\RpcRequestInterface $request): \kuiper\rpc\message\RpcResponseInterface
            {
                return new RpcResponse($request, ['ok']);
            }
        };
    }

    private function clientMiddleware(): TraceRpcClient
    {
        return new TraceRpcClient($this->telemetry, new TelemetryMetrics($this->telemetry));
    }

    /**
     * @return array{0: InMemoryExporter, 1: Telemetry}
     */
    private function createTelemetry(): array
    {
        $storage = new InMemoryExporter();
        $provider = TracerProvider::builder()
            ->addSpanProcessor(new SimpleSpanProcessor($storage))
            ->build();

        return [$storage, new Telemetry(true, $provider, null, null, TraceContextPropagator::getInstance())];
    }
}
