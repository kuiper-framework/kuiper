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

use GuzzleHttp\Promise as P;
use GuzzleHttp\Promise\PromiseInterface;
use kuiper\otel\Telemetry;
use kuiper\otel\TelemetryMetrics;
use OpenTelemetry\API\Common\Time\SystemClock;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use OpenTelemetry\SemConv\Attributes\HttpAttributes;
use OpenTelemetry\SemConv\Attributes\ServerAttributes;
use OpenTelemetry\SemConv\Attributes\UrlAttributes;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * HTTP 出站埋点：Guzzle handler 中间件，生成 CLIENT span 并记录指标.
 *
 * 按 W3C tracecontext 规范把 `traceparent` 注入请求头，下游服务提取后
 * 双方 span 归属同一条 trace。
 *
 * 用法（`application.http_client.default.middleware` 里加本类名，
 * `OtelConfiguration` 会在启用时自动加进去）：
 *
 * ```yaml
 * application:
 *   http_client:
 *     default:
 *       middleware: [kuiper\otel\middleware\TraceGuzzleRequest]
 * ```
 */
final class TraceGuzzleRequest
{
    public function __construct(
        private readonly Telemetry $telemetry,
        private readonly TelemetryMetrics $metrics,
    ) {
    }

    /**
     * Guzzle 中间件签名：接收下一层 handler，返回包了一层埋点的 handler.
     *
     * @param callable(RequestInterface, array<string, mixed>): PromiseInterface $handler
     *
     * @return callable(RequestInterface, array<string, mixed>): PromiseInterface
     */
    public function __invoke(callable $handler): callable
    {
        $telemetry = $this->telemetry;
        $metrics = $this->metrics;

        return static function (RequestInterface $request, array $options) use ($telemetry, $metrics, $handler): PromiseInterface {
            // 用注入的 Telemetry 实例判断，避免静态实例为空时静默跳过埋点
            if (!$telemetry->isStarted()) {
                return $handler($request, $options);
            }

            // duration 用单调时钟计算，span 时间戳用 epoch 纳秒（OTel 要求）
            $startMonotonic = hrtime(true);
            $startEpochNanos = SystemClock::create()->now();
            $uri = $request->getUri();
            $method = $request->getMethod();
            $serverAddress = $uri->getHost();
            $serverPort = $uri->getPort() ?? ('https' === $uri->getScheme() ? 443 : 80);

            $tracer = $telemetry->tracer('kuiper.http');
            $span = $tracer
                ->spanBuilder(sprintf('%s %s', $method, $serverAddress))
                ->setSpanKind(SpanKind::KIND_CLIENT)
                ->setAttribute(HttpAttributes::HTTP_REQUEST_METHOD, $method)
                ->setAttribute(UrlAttributes::URL_FULL, self::redactUri($uri))
                ->setAttribute(UrlAttributes::URL_SCHEME, $uri->getScheme() ?: 'http')
                ->setAttribute(UrlAttributes::URL_PATH, $uri->getPath())
                ->setAttribute(ServerAttributes::SERVER_ADDRESS, $serverAddress)
                ->setAttribute(ServerAttributes::SERVER_PORT, $serverPort)
                ->setStartTimestamp($startEpochNanos)
                ->startSpan();
            $scope = $span->activate();
            try {
                // 在激活本 span 的上下文里注入 traceparent，下游才能接上
                $injectedRequest = $request;
                foreach ($telemetry->injectIntoCarrier() as $name => $value) {
                    $injectedRequest = $injectedRequest->withHeader($name, $value);
                }
            } catch (\Throwable $e) {
                $scope->detach();
                $span->end();

                throw $e;
            }

            $finish = static function (?ResponseInterface $response, ?\Throwable $error) use ($span, $metrics, $startMonotonic, $method, $serverAddress): void {
                $attributes = [
                    HttpAttributes::HTTP_REQUEST_METHOD => $method,
                    ServerAttributes::SERVER_ADDRESS => $serverAddress,
                ];
                if (null !== $response) {
                    $statusCode = $response->getStatusCode();
                    $span->setAttribute(HttpAttributes::HTTP_RESPONSE_STATUS_CODE, $statusCode);
                    if ($statusCode >= 500) {
                        $span->setStatus(StatusCode::STATUS_ERROR, sprintf('HTTP status code %d', $statusCode));
                    }
                    $attributes[HttpAttributes::HTTP_RESPONSE_STATUS_CODE] = $statusCode;
                }
                if (null !== $error) {
                    $span->recordException($error);
                    $span->setStatus(StatusCode::STATUS_ERROR, $error->getMessage());
                    $span->setAttribute(ErrorAttributes::ERROR_TYPE, $error::class);
                    $attributes[ErrorAttributes::ERROR_TYPE] = $error::class;
                }
                $span->end();
                $durationSeconds = (hrtime(true) - $startMonotonic) / 1_000_000_000;
                $metrics->recordHttpClientRequest($durationSeconds, $attributes);
            };

            // handler 可能同步抛异常（Guzzle 中间件栈对非法请求的常见形态）：
            // 必须结束 span 并 detach，否则 span 永不导出，且残留的激活上下文
            // 会让同一 worker 里后续 span 全部错误地挂到这条未结束的 CLIENT span 下
            try {
                $promise = $handler($injectedRequest, $options);
            } catch (\Throwable $e) {
                $finish(null, $e);
                $scope->detach();

                throw $e;
            }

            return $promise
                ->then(static function (ResponseInterface $response) use ($finish, $scope) {
                    $finish($response, null);
                    $scope->detach();

                    return $response;
                }, static function (\Throwable $reason) use ($finish, $scope) {
                    $finish(null, $reason);
                    $scope->detach();

                    return P\Create::rejectionFor($reason);
                });
        };
    }

    /**
     * 构造用于 url.full 的地址；去掉 userinfo，避免凭据进 span.
     */
    private static function redactUri(\Psr\Http\Message\UriInterface $uri): string
    {
        $url = $uri->getScheme().'://'.$uri->getHost();
        if (null !== $uri->getPort()) {
            $url .= ':'.$uri->getPort();
        }
        $url .= $uri->getPath();
        if ('' !== $uri->getQuery()) {
            $url .= '?'.$uri->getQuery();
        }

        return $url;
    }
}
