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

namespace kuiper\otel\middleware;

use kuiper\otel\Telemetry;
use kuiper\otel\TelemetryMetrics;
use OpenTelemetry\API\Common\Time\SystemClock;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use OpenTelemetry\SemConv\Attributes\HttpAttributes;
use OpenTelemetry\SemConv\Attributes\NetworkAttributes;
use OpenTelemetry\SemConv\Attributes\ServerAttributes;
use OpenTelemetry\SemConv\Attributes\UrlAttributes;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * HTTP 入站埋点：PSR-15 中间件，生成 SERVER span 并记录 HTTP 指标.
 *
 * 从请求头里提取 W3C tracecontext（traceparent），使上游服务发起的
 * 调用与本地处理 span 属于同一条 trace。
 *
 * 把类名加进 `application.web.middleware` 数组开头即可生效
 * （`OtelConfiguration` 会在启用时自动加进去）。
 */
final class TraceWebRequest implements MiddlewareInterface
{
    public function __construct(
        private readonly Telemetry $telemetry,
        private readonly TelemetryMetrics $metrics,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // 用注入的 Telemetry 实例判断，而不是进程级静态实例：
        // 手工构造 Telemetry 或测试中未 setInstance() 时，静态实例为空会
        // 让中间件静默跳过全部埋点，尽管手上就有可用的 Telemetry
        if (!$this->telemetry->isStarted()) {
            return $handler->handle($request);
        }

        // duration 用单调时钟计算，span 时间戳用 epoch 纳秒（OTel 要求）
        $startMonotonic = hrtime(true);
        $startEpochNanos = SystemClock::create()->now();
        $method = $request->getMethod();
        $path = $request->getUri()->getPath();
        $uri = $request->getUri();
        $serverParams = $request->getServerParams();

        $span = $this->telemetry->tracer('kuiper.http')
            ->spanBuilder(sprintf('%s %s', $method, self::normalizeRoute($path)))
            ->setSpanKind(SpanKind::KIND_SERVER)
            // 从请求头提取上游传播的 trace 上下文；没有头时作为根 span
            ->setParent($this->telemetry->propagator()->extract($request->getHeaders()))
            ->setStartTimestamp($startEpochNanos)
            ->setAttribute(HttpAttributes::HTTP_REQUEST_METHOD, $method)
            ->setAttribute(UrlAttributes::URL_PATH, $path)
            ->setAttribute(UrlAttributes::URL_SCHEME, $uri->getScheme() ?: 'http')
            ->setAttribute(ServerAttributes::SERVER_PORT, $uri->getPort())
            ->setAttribute(NetworkAttributes::NETWORK_PEER_ADDRESS, $serverParams['REMOTE_ADDR'] ?? null)
            ->setAttribute(NetworkAttributes::NETWORK_PEER_PORT, $serverParams['REMOTE_PORT'] ?? null)
            ->startSpan();
        $scope = $span->activate();

        try {
            $response = $handler->handle($request);
            $statusCode = $response->getStatusCode();
            $span->setAttribute(HttpAttributes::HTTP_RESPONSE_STATUS_CODE, $statusCode);
            if ($statusCode >= 500) {
                $span->setStatus(StatusCode::STATUS_ERROR, sprintf('HTTP status code %d', $statusCode));
            }
            $attributes = $this->httpMetricAttributes($method, $statusCode, $path);
            $span->end();
            $this->metrics->recordHttpServerRequest($this->durationSeconds($startMonotonic), $attributes);

            return $response;
        } catch (\Throwable $exception) {
            $span->recordException($exception);
            $span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());
            $span->setAttribute(ErrorAttributes::ERROR_TYPE, $exception::class);
            $span->end();
            $this->metrics->recordHttpServerRequest($this->durationSeconds($startMonotonic), $this->httpMetricAttributes(
                $method,
                null,
                $path,
                $exception::class
            ));

            throw $exception;
        } finally {
            $scope->detach();
        }
    }

    /**
     * 指标只保留低基数属性.
     *
     * @return array<non-empty-string, array<mixed>|bool|float|int|string|null>
     */
    private function httpMetricAttributes(string $method, ?int $statusCode, string $path, ?string $errorType = null): array
    {
        /** @var array<non-empty-string, array<mixed>|bool|float|int|string|null> $attributes */
        $attributes = [
            HttpAttributes::HTTP_REQUEST_METHOD => $method,
            // 按 Slim 路由习惯把路径里的数字段替换成 {id}，控制指标基数
            HttpAttributes::HTTP_ROUTE => self::normalizeRoute($path),
        ];
        if (null !== $statusCode) {
            $attributes[HttpAttributes::HTTP_RESPONSE_STATUS_CODE] = $statusCode;
        } else {
            $attributes[ErrorAttributes::ERROR_TYPE] = $errorType ?? '_OTHER';
        }

        return $attributes;
    }

    private function durationSeconds(int $startTimeNanos): float
    {
        return (hrtime(true) - $startTimeNanos) / 1_000_000_000;
    }

    /**
     * 把路径中的数字/uuid 段归一化为 {id}，降低 span 名与指标基数.
     */
    private static function normalizeRoute(string $path): string
    {
        return preg_replace(
            ['#/[0-9]+(?=/|$)#', '#/[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}#'],
            '/{id}',
            $path
        ) ?? $path;
    }
}
