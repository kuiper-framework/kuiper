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
use kuiper\otel\middleware\TraceWebRequest;
use kuiper\otel\TelemetryMetrics;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class TraceWebRequestTest extends TestCase
{
    private InMemoryExporter $storage;
    private Telemetry $telemetry;
    private TraceWebRequest $middleware;

    protected function setUp(): void
    {
        $this->storage = new InMemoryExporter();
        $provider = TracerProvider::builder()
            ->addSpanProcessor(new SimpleSpanProcessor($this->storage))
            ->build();
        $this->telemetry = new Telemetry(true, $provider, null, null, TraceContextPropagator::getInstance());
        Telemetry::setInstance($this->telemetry);
        $this->middleware = new TraceWebRequest($this->telemetry, new TelemetryMetrics($this->telemetry));
    }

    protected function tearDown(): void
    {
        Telemetry::setInstance(null);
    }

    private function createHandler(ResponseInterface $response): RequestHandlerInterface
    {
        return new class($response) implements RequestHandlerInterface {
            public function __construct(private readonly ResponseInterface $response)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };
    }

    public function testCreatesServerSpanAndContinuesUpstreamTrace(): void
    {
        // 上游传播的 traceparent：trace id 与 span id 必须是合法的十六进制串
        $traceId = '11111111111111111111111111111111';
        $spanId = '2222222222222222';
        $request = new \GuzzleHttp\Psr7\ServerRequest('GET', 'http://127.0.0.1:8090/api/users/42?limit=10', [
            'traceparent' => sprintf('00-%s-%s-01', $traceId, $spanId),
        ]);

        $response = $this->middleware->process($request, $this->createHandler(new \GuzzleHttp\Psr7\Response(200)));

        $this->assertSame(200, $response->getStatusCode());
        $spans = $this->storage->getSpans();
        $this->assertCount(1, $spans);

        $span = $spans[0];
        $this->assertSame('GET /api/users/{id}', $span->getName());
        // 提取上游上下文：SERVER span 与上游属于同一条 trace
        $this->assertSame($traceId, $span->getTraceId());
        $attributes = $span->getAttributes()->toArray();
        $this->assertSame('GET', $attributes['http.request.method']);
        $this->assertSame('/api/users/42', $attributes['url.path']);
        $this->assertSame(200, $attributes['http.response.status_code']);
    }

    public function testRootSpanWithoutUpstreamHeader(): void
    {
        $request = new \GuzzleHttp\Psr7\ServerRequest('POST', 'http://127.0.0.1/orders');
        $this->middleware->process($request, $this->createHandler(new \GuzzleHttp\Psr7\Response(201)));

        $spans = $this->storage->getSpans();
        $this->assertCount(1, $spans);
        $this->assertSame('POST /orders', $spans[0]->getName());
        $this->assertSame(32, strlen($spans[0]->getTraceId()));
    }

    public function testMarksSpanErrorWhenHandlerThrows(): void
    {
        $request = new \GuzzleHttp\Psr7\ServerRequest('GET', 'http://127.0.0.1/boom');
        $handler = new class() implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new \RuntimeException('boom');
            }
        };

        try {
            $this->middleware->process($request, $handler);
            $this->fail('exception should be rethrown');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $spans = $this->storage->getSpans();
        $this->assertCount(1, $spans);
        $this->assertSame(StatusCode::STATUS_ERROR, $spans[0]->getStatus()->getCode());
    }

    public function testDisabledTelemetryPassesThrough(): void
    {
        // 旧实现开关判断读静态 Telemetry::isEnabled()，此测试靠替换静态实例、
        // 却给 middleware 注入 enabled 实例来模拟「关闭」——这恰是静态开关与
        // 注入实例脱节的缺陷模式。现在开关跟随注入实例，关闭场景直接注入
        // disabled 的 Telemetry
        $telemetry = new Telemetry(false, null, null, null, TraceContextPropagator::getInstance());
        Telemetry::setInstance($telemetry);
        $middleware = new TraceWebRequest($telemetry, new TelemetryMetrics($telemetry));

        $request = new \GuzzleHttp\Psr7\ServerRequest('GET', 'http://127.0.0.1/');
        $response = new \GuzzleHttp\Psr7\Response(204);
        $result = $middleware->process($request, $this->createHandler($response));

        $this->assertSame($response, $result);
        $this->assertEmpty($this->storage->getSpans());
    }
}
