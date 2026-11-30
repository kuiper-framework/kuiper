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
use OpenTelemetry\SemConv\Incubating\Attributes\RpcIncubatingAttributes;

/**
 * RPC 服务端埋点：生成 SERVER span 并记录指标.
 *
 * 从 RpcRequest attribute 提取 W3C traceparent（由 HttpJsonRpcCodec
 * 从 HTTP header 桥接而来），与客户端 TraceRpcClient 注入的 CLIENT span
 * 归属同一条 trace。span 名与属性遵循 OpenTelemetry RPC 语义约定。
 *
 * 配置方式（`application.rpc.server.middleware`，OtelConfiguration 启用时自动挂载）：
 *
 * ```yaml
 * application:
 *   rpc:
 *     server:
 *       middleware: [kuiper\otel\middleware\TraceRpcServer]
 * ```
 */
final class TraceRpcServer implements MiddlewareInterface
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
            ->setSpanKind(SpanKind::KIND_SERVER)
            ->setAttribute(RpcAttributes::RPC_SYSTEM_NAME, 'jsonrpc')
            ->setAttribute(RpcIncubatingAttributes::RPC_SERVICE, $rpcService)
            ->setAttribute(RpcAttributes::RPC_METHOD, $rpcName)
            ->setStartTimestamp($startEpochNanos);

        // 提取客户端传播的 trace context，接续同一条 trace
        $traceparent = $request->getAttribute('traceparent');
        $parentContext = null;
        if (is_string($traceparent) && '' !== $traceparent) {
            $parentContext = $this->telemetry->propagator()->extract(['traceparent' => $traceparent]);
            $spanBuilder = $spanBuilder->setParent($parentContext);
        }

        $span = $spanBuilder->startSpan();
        $scope = $span->activate();
        try {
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
        $this->metrics->recordHttpServerRequest(
            (hrtime(true) - $startMonotonicNanos) / 1_000_000_000,
            $attributes
        );
    }

    /**
     * 客户端 targetClass 是 PHP 接口名（\ 分隔），服务端是服务定位器名
     * （. 分隔）；统一取末段，保证两端 span 名一致（与 TraceRpcClient::shortClassName
     * 保持相同算法，两个中间件的 span 名必须一致）.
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
