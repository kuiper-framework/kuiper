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
use OpenTelemetry\Contrib\Otlp\LogsExporter;
use OpenTelemetry\Contrib\Otlp\MetricExporter;
use OpenTelemetry\Contrib\Otlp\OtlpHttpTransportFactory;
use OpenTelemetry\Contrib\Otlp\SpanExporter;
use OpenTelemetry\SDK\Common\Export\TransportInterface;
use OpenTelemetry\SDK\Logs\LogRecordExporterInterface;
use OpenTelemetry\SDK\Metrics\PushMetricExporterInterface;
use OpenTelemetry\SDK\Metrics\TemporalityPreference;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;

/**
 * OTLP/HTTP(protobuf) 导出器工厂.
 *
 * 通过 PSR-18 客户端（优先发现 Guzzle）把 span/metric/log 推到 OpenTelemetry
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

    public function createLogsExporter(): LogRecordExporterInterface
    {
        return new LogsExporter($this->createTransport(Signals::LOGS));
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
     * 按信号推导导出地址：
     * - endpoint 未带路径时补上信号默认路径（`/v1/traces`、`/v1/metrics`、`/v1/logs`）；
     * - endpoint 带的路径以信号路径结尾（`/v1/traces`、`/v1/metrics`、`/v1/logs`）时，
     *   按当前信号替换该段，避免 metrics 复用 traces 的地址；
     * - 其它显式路径（用户自定义的网关路径）原样使用.
     */
    private function resolveEndpoint(string $signal): string
    {
        $endpoint = $this->options->getEndpoint();
        $signalPath = match ($signal) {
            Signals::TRACE => 'v1/traces',
            Signals::METRICS => 'v1/metrics',
            Signals::LOGS => 'v1/logs',
            default => throw new OtelException(sprintf('不支持的 OTLP 信号: %s', $signal)),
        };
        $path = parse_url($endpoint, PHP_URL_PATH);
        if (!is_string($path) || '' === trim($path, '/')) {
            return rtrim($endpoint, '/').'/'.$signalPath;
        }

        $trimmed = rtrim($path, '/');
        foreach (['/v1/traces', '/v1/metrics', '/v1/logs'] as $knownSignalPath) {
            if (str_ends_with($trimmed, $knownSignalPath)) {
                $replaced = substr($trimmed, 0, -strlen($knownSignalPath)).'/'.$signalPath;

                return $this->replacePath($endpoint, $trimmed, $replaced);
            }
        }

        // 用户显式指定了自定义路径，原样使用
        return $endpoint;
    }

    /**
     * 替换 URL 中的路径部分，保留协议、主机与查询串.
     *
     * 只对 path 段做替换：此前用 strpos 在整个 URL 里定位，query 中出现
     * 形如 `/v1/traces` 的字面量时会替换错位置.
     */
    private function replacePath(string $endpoint, string $oldPath, string $newPath): string
    {
        $parts = parse_url($endpoint);
        if (false === $parts || !isset($parts['path']) || !str_contains($parts['path'], $oldPath)) {
            return $endpoint;
        }

        $url = ($parts['scheme'] ?? 'http').'://'.($parts['host'] ?? '');
        if (isset($parts['port'])) {
            $url .= ':'.$parts['port'];
        }
        $url .= str_replace($oldPath, $newPath, $parts['path']);
        if (isset($parts['query'])) {
            $url .= '?'.$parts['query'];
        }
        if (isset($parts['fragment'])) {
            $url .= '#'.$parts['fragment'];
        }

        return $url;
    }
}
