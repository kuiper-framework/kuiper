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

use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use kuiper\otel\Telemetry;
use kuiper\otel\middleware\TraceGuzzleRequest;
use kuiper\otel\TelemetryMetrics;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

class TraceGuzzleRequestTest extends TestCase
{
    private InMemoryExporter $storage;
    private TraceGuzzleRequest $middleware;

    protected function setUp(): void
    {
        $this->storage = new InMemoryExporter();
        $provider = TracerProvider::builder()
            ->addSpanProcessor(new SimpleSpanProcessor($this->storage))
            ->build();
        $telemetry = new Telemetry(true, $provider, null, null, TraceContextPropagator::getInstance());
        Telemetry::setInstance($telemetry);
        $this->middleware = new TraceGuzzleRequest($telemetry, new TelemetryMetrics($telemetry));
    }

    protected function tearDown(): void
    {
        Telemetry::setInstance(null);
    }

    private function runRequest(RequestInterface $request, ResponseInterface $response): array
    {
        /** @var array<int, RequestInterface> $seen */
        $seen = [];
        $handler = static function (RequestInterface $req, array $options) use (&$seen, $response): PromiseInterface {
            $seen[] = $req;

            return Create::promiseFor($response);
        };
        $clientHandler = ($this->middleware)($handler);
        // Guzzle promise 需要等待兑现，then 回调（结束 span、记录指标）才会执行
        $clientHandler($request, [])->wait();

        return $seen;
    }

    public function testInjectsTraceparentAndCreatesClientSpan(): void
    {
        $request = new \GuzzleHttp\Psr7\Request('GET', 'http://127.0.0.1:8428/api/v1/status/buildinfo');
        $response = new \GuzzleHttp\Psr7\Response(200);

        $seen = $this->runRequest($request, $response);

        // 请求头注入了 W3C traceparent
        $this->assertCount(1, $seen);
        $traceparent = $seen[0]->getHeaderLine('traceparent');
        // SDK 生成的 trace id 带 W3C random flag（0x02），采样位 0x01，组合为 01/03
        $this->assertMatchesRegularExpression('#^00-[0-9a-f]{32}-[0-9a-f]{16}-0[13]$#', $traceparent);

        // 生成了 CLIENT span
        $spans = $this->storage->getSpans();
        $this->assertCount(1, $spans);
        $this->assertSame('GET 127.0.0.1', $spans[0]->getName());
        $attributes = $spans[0]->getAttributes()->toArray();
        $this->assertSame('http://127.0.0.1:8428/api/v1/status/buildinfo', $attributes['url.full']);
        $this->assertSame(200, $attributes['http.response.status_code']);

        // span 的 trace id 与注入的 traceparent 一致
        $this->assertSame(substr($traceparent, 3, 32), $spans[0]->getTraceId());
    }

    public function testDisabledTelemetryPassesThroughWithoutHeaders(): void
    {
        // 旧实现开关判断读静态 Telemetry::isEnabled()，此测试靠替换静态实例、
        // 却给 middleware 注入 enabled 实例来模拟「关闭」——这恰是静态开关与
        // 注入实例脱节的缺陷模式。现在开关跟随注入实例，关闭场景直接注入
        // disabled 的 Telemetry
        $telemetry = new Telemetry(false, null, null, null, TraceContextPropagator::getInstance());
        Telemetry::setInstance($telemetry);
        $middleware = new TraceGuzzleRequest($telemetry, new TelemetryMetrics($telemetry));

        $request = new \GuzzleHttp\Psr7\Request('GET', 'http://example.com/api');
        $response = new \GuzzleHttp\Psr7\Response(200);
        $seen = [];
        $handler = static function (RequestInterface $req) use (&$seen, $response): PromiseInterface {
            $seen[] = $req;

            return Create::promiseFor($response);
        };
        $middleware($handler)($request, [])->wait();

        $this->assertCount(1, $seen);
        $this->assertFalse($seen[0]->hasHeader('traceparent'));
        $this->assertEmpty($this->storage->getSpans());
    }

    public function testSynchronousHandlerExceptionEndsSpanAndDetachesScope(): void
    {
        // handler 同步抛异常时，span 必须被结束并导出、激活的上下文必须 detach，
        // 否则后续 span 会被错误地挂到这条未结束的 CLIENT span 下（span 树污染）
        $handler = static function (): never {
            throw new \RuntimeException('sync boom');
        };
        $clientHandler = ($this->middleware)($handler);
        $request = new \GuzzleHttp\Psr7\Request('GET', 'http://example.com/api');

        try {
            $clientHandler($request, []);
            $this->fail('异常应原样上抛');
        } catch (\RuntimeException $e) {
            $this->assertSame('sync boom', $e->getMessage());
        }

        $spans = $this->storage->getSpans();
        $this->assertCount(1, $spans);
        $this->assertSame('GET example.com', $spans[0]->getName());
        $this->assertTrue($spans[0]->hasEnded());

        // 上下文已 detach：新建的 span 不应以泄漏的 CLIENT span 为 parent
        $child = Telemetry::getInstance()->tracer('probe')->spanBuilder('probe-child')->startSpan();
        $child->end();
        $all = $this->storage->getSpans();
        $this->assertSame('probe-child', $all[1]->getName());
        $this->assertSame('0000000000000000', $all[1]->getParentSpanId());
    }
}
