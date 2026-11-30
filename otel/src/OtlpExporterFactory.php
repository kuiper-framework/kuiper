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

namespace kuiper\otel;

use OpenTelemetry\API\Signals;
use OpenTelemetry\Contrib\Otlp\ContentTypes;
use OpenTelemetry\Contrib\Otlp\MetricExporter;
use OpenTelemetry\Contrib\Otlp\OtlpHttpTransportFactory;
use OpenTelemetry\Contrib\Otlp\SpanExporter;
use OpenTelemetry\SDK\Common\Export\TransportInterface;
use OpenTelemetry\SDK\Metrics\PushMetricExporterInterface;
use OpenTelemetry\SDK\Metrics\TemporalityPreference;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;

/**
 * OTLP/HTTP(protobuf) 导出器工厂.
 *
 * 通过 PSR-18 客户端（优先发现 Guzzle）把 span/metric 推到 OpenTelemetry
 * Collector，不依赖 ext-grpc。
 */
final class OtlpExporterFactory
{
    public function __construct(private readonly TelemetryOptions $options)
    {
    }

    public function createSpanExporter(): SpanExporterInterface
    {
        return new SpanExporter($this->createTransport(Signals::TRACE));
    }

    public function createMetricExporter(): PushMetricExporterInterface
    {
        // VictoriaMetrics 不支持 delta 语义，固定用 cumulative
        return new MetricExporter($this->createTransport(Signals::METRICS), TemporalityPreference::cumulative());
    }

    /**
     * @return TransportInterface<ContentTypes::PROTOBUF>
     */
    private function createTransport(string $signal): TransportInterface
    {
        $endpoint = $this->resolveEndpoint($signal);
        $factory = new OtlpHttpTransportFactory();

        try {
            return $factory->create(
                $endpoint,
                ContentTypes::PROTOBUF,
                $this->options->getHeaders(),
                null,
                $this->options->getTimeoutMs() / 1000.0
            );
        } catch (\Throwable $e) {
            throw new OtelException(sprintf('创建 OTLP 导出通道失败（endpoint: %s）: %s', $endpoint, $e->getMessage()), 0, $e);
        }
    }

    /**
     * 按信号推导导出地址：endpoint 未带路径时补上信号默认路径
     * （`/v1/traces`、`/v1/metrics`），已带路径时原样使用.
     */
    private function resolveEndpoint(string $signal): string
    {
        $endpoint = $this->options->getEndpoint();
        $path = parse_url($endpoint, PHP_URL_PATH);
        if (is_string($path) && '' !== trim($path, '/')) {
            // 用户显式指定了路径（如 /v1/traces），不再拼接
            return $endpoint;
        }
        $signalPath = match ($signal) {
            Signals::TRACE => 'v1/traces',
            Signals::METRICS => 'v1/metrics',
            default => throw new OtelException(sprintf('不支持的 OTLP 信号: %s', $signal)),
        };

        return rtrim($endpoint, '/').'/'.$signalPath;
    }
}
