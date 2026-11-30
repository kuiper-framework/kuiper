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

namespace kuiper\rpc\otel;

use kuiper\otel\Telemetry;
use kuiper\otel\TelemetryMetrics;
use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\message\RpcResponseInterface;
use kuiper\rpc\middleware\MiddlewareInterface;
use kuiper\rpc\RpcRequestHandlerInterface;
use OpenTelemetry\API\Common\Time\SystemClock;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use OpenTelemetry\SemConv\Attributes\RpcAttributes;
use OpenTelemetry\SemConv\Attributes\ServerAttributes;
use OpenTelemetry\SemConv\Incubating\Attributes\RpcIncubatingAttributes;

/**
 * RPC 客户端埋点：生成 CLIENT span 并记录指标.
 *
 * span 名与属性遵循 OpenTelemetry RPC 语义约定（`rpc.service`、
 * `rpc.method`、`server.address` 等）。traceparent 会写入 RpcRequest
 * 的 attributes（键 `traceparent`），服务端中间件可从中提取并接续 trace。
 *
 * 配置方式（`application.rpc.default.middlewares` 或按服务的
 * `services.<name>.middlewares`）：
 *
 * ```yaml
 * application:
 *   rpc:
 *     default:
 *       middlewares: [kuiper\otel\middleware\TraceRpcClient]
 * ```
 */
final class TraceRpcClient implements MiddlewareInterface
{
    public function __construct(
        private readonly Telemetry $telemetry,
        private readonly TelemetryMetrics $metrics,
    ) {
    }

    public function process(RpcRequestInterface $request, RpcRequestHandlerInterface $handler): RpcResponseInterface
    {
        if (!Telemetry::isEnabled()) {
            return $handler->handle($request);
        }

        $rpcMethod = $request->getRpcMethod();
        $rpcService = $rpcMethod->getTargetClass();
        $rpcName = $rpcMethod->getMethodName();

        // duration 用单调时钟计算，span 时间戳用 epoch 纳秒
        $startMonotonic = hrtime(true);
        $startEpochNanos = SystemClock::create()->now();
        $spanBuilder = $this->telemetry->tracer('kuiper.rpc')
            ->spanBuilder(sprintf('%s/%s', self::shortClassName($rpcService), $rpcName))
            ->setSpanKind(SpanKind::KIND_CLIENT)
            ->setAttribute(RpcAttributes::RPC_SYSTEM_NAME, 'jsonrpc')
            ->setAttribute(RpcIncubatingAttributes::RPC_SERVICE, $rpcService)
            ->setAttribute(RpcAttributes::RPC_METHOD, $rpcName)
            ->setStartTimestamp($startEpochNanos);

        $endpoint = $request->getEndpoint();
        if (null !== $endpoint) {
            $spanBuilder = $spanBuilder
                ->setAttribute(ServerAttributes::SERVER_ADDRESS, $endpoint->getHost())
                ->setAttribute(ServerAttributes::SERVER_PORT, $endpoint->getPort());
        }
        $span = $spanBuilder->startSpan();
        $scope = $span->activate();
        try {
            // traceparent 放进请求属性；服务端中间件可提取后接续 trace
            foreach ($this->telemetry->injectIntoCarrier() as $name => $value) {
                $request = $request->withAttribute($name, $value);
            }
            $response = $handler->handle($request);

            $error = $response->getError();
            if (null !== $error) {
                $span->recordException($error);
                $span->setStatus(StatusCode::STATUS_ERROR, $error->getMessage());
                $span->setAttribute(ErrorAttributes::ERROR_TYPE, $error::class);
            }
            $span->end();
            $this->recordMetric($startMonotonic, self::shortClassName($rpcService), null !== $error ? $error::class : null);

            return $response;
        } catch (\Throwable $exception) {
            $span->recordException($exception);
            $span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());
            $span->setAttribute(ErrorAttributes::ERROR_TYPE, $exception::class);
            $span->end();
            $this->recordMetric($startMonotonic, self::shortClassName($rpcService), $exception::class);

            throw $exception;
        } finally {
            $scope->detach();
        }
    }

    private function recordMetric(int $startMonotonicNanos, string $service, ?string $errorType): void
    {
        $attributes = [
            RpcIncubatingAttributes::RPC_SERVICE => $service,
            RpcAttributes::RPC_SYSTEM_NAME => 'jsonrpc',
        ];
        if (null !== $errorType) {
            $attributes[ErrorAttributes::ERROR_TYPE] = $errorType;
        }
        $this->metrics->recordHttpClientRequest(
            (hrtime(true) - $startMonotonicNanos) / 1_000_000_000,
            $attributes
        );
    }

    /**
     * 客户端 targetClass 是 PHP 接口名（\ 分隔），服务端是服务定位器名（. 分隔）；
     * 统一取末段，保证两端 span 名一致（与 TraceRpcServer::shortClassName 保持相同算法）.
     */
    private static function shortClassName(string $className): string
    {
        $pos = strrpos($className, '\\');
        if (false !== $pos) {
            $className = substr($className, $pos + 1);
        }
        $pos = strrpos($className, '.');

        return false === $pos ? $className : substr($className, $pos + 1);
    }
}
