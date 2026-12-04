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

use Monolog\Level;

/**
 * OTel 配置值对象.
 *
 * 从 `application.otel` 配置节解析，构造时完成全部校验，
 * 之后是不可变数据（所有属性 readonly）。非法配置直接抛出可读异常。
 */
final class TelemetryOptions
{
    /** 目前仅支持 OTLP over HTTP/protobuf（不依赖 ext-grpc） */
    public const PROTOCOL_HTTP_PROTOBUF = 'http/protobuf';

    /**
     * @param array<string, string> $headers OTLP 导出附带的 HTTP 头
     */
    private function __construct(
        private readonly bool $enabled,
        private readonly string $serviceName,
        private readonly ?string $serviceVersion,
        private readonly string $endpoint,
        private readonly string $protocol,
        private readonly array $headers,
        private readonly int $timeoutMs,
        private readonly bool $tracesEnabled,
        private readonly bool $metricsEnabled,
        private readonly bool $logsEnabled,
        private readonly Level $logsLevel,
        private readonly float $samplerArg,
        private readonly int $metricExportIntervalMs,
        private readonly bool $dbEnabled,
        private readonly bool $redisEnabled,
        private readonly bool $httpServerEnabled,
        private readonly bool $httpClientEnabled,
        private readonly bool $rpcEnabled,
    ) {
    }

    /**
     * @param array<mixed> $config `application.otel` 配置节
     */
    public static function fromConfig(array $config): self
    {
        $enabled = self::boolValue($config['enabled'] ?? null, false);
        $serviceName = self::stringValue($config['service_name'] ?? null);

        // logs 信号先解析：service_name 的必填判定覆盖任一开启的信号
        // （logs 独立于总开关，见 isAnySignalEnabled()）
        $logs = self::section($config, 'logs');
        $logsEnabled = self::boolValue($logs['enabled'] ?? null, false);
        $logsLevel = self::parseLevel(self::stringValue($logs['level'] ?? null) ?? 'warning');

        if (null === $serviceName) {
            if ($enabled) {
                throw new OtelException('启用 OTel 必须配置 service_name（环境变量 OTEL_SERVICE_NAME）');
            }
            if ($logsEnabled) {
                throw new OtelException('启用 OTel logs（application.otel.logs.enabled）必须配置 service_name（环境变量 OTEL_SERVICE_NAME）');
            }
        }

        $exporter = self::section($config, 'exporter');
        $endpoint = self::stringValue($exporter['endpoint'] ?? null) ?? 'http://127.0.0.1:4318';
        if (false === filter_var($endpoint, FILTER_VALIDATE_URL)) {
            throw new OtelException(sprintf('OTLP endpoint 非法: "%s"（环境变量 OTEL_EXPORTER_OTLP_ENDPOINT）', $endpoint));
        }

        $protocol = self::stringValue($exporter['protocol'] ?? null) ?? self::PROTOCOL_HTTP_PROTOBUF;
        if (self::PROTOCOL_HTTP_PROTOBUF !== $protocol) {
            throw new OtelException(sprintf('OTLP 协议仅支持 "%s"，当前值: "%s"（环境变量 OTEL_EXPORTER_OTLP_PROTOCOL）', self::PROTOCOL_HTTP_PROTOBUF, $protocol));
        }

        $traces = self::section($config, 'traces');
        $samplerArg = self::floatValue($traces['sampler_arg'] ?? null, 1.0);
        if ($samplerArg < 0.0 || $samplerArg > 1.0) {
            throw new OtelException(sprintf('采样率 sampler_arg 必须在 0.0 到 1.0 之间，当前值: %f（环境变量 OTEL_SAMPLER_ARG）', $samplerArg));
        }

        $metrics = self::section($config, 'metrics');
        $exportIntervalMs = self::intValue($metrics['export_interval_ms'] ?? null, 60000);
        if ($exportIntervalMs <= 0) {
            throw new OtelException(sprintf('指标导出间隔 export_interval_ms 必须大于 0，当前值: %d（环境变量 OTEL_METRIC_EXPORT_INTERVAL_MS）', $exportIntervalMs));
        }

        $instrumentation = self::section($config, 'instrumentation');

        return new self(
            enabled: $enabled,
            serviceName: $serviceName ?? 'unknown_service',
            serviceVersion: self::stringValue($config['service_version'] ?? null),
            endpoint: $endpoint,
            protocol: $protocol,
            headers: self::parseHeaders($exporter['headers'] ?? null),
            timeoutMs: self::intValue($exporter['timeout'] ?? null, 10000),
            tracesEnabled: self::boolValue($traces['enabled'] ?? null, true),
            metricsEnabled: self::boolValue($metrics['enabled'] ?? null, true),
            logsEnabled: $logsEnabled,
            logsLevel: $logsLevel,
            samplerArg: $samplerArg,
            metricExportIntervalMs: $exportIntervalMs,
            dbEnabled: self::boolValue($instrumentation['db'] ?? null, true),
            redisEnabled: self::boolValue($instrumentation['redis'] ?? null, true),
            httpServerEnabled: self::boolValue($instrumentation['http_server'] ?? null, true),
            httpClientEnabled: self::boolValue($instrumentation['http_client'] ?? null, true),
            rpcEnabled: self::boolValue($instrumentation['rpc'] ?? null, true),
        );
    }

    /**
     * 未启用 OTel 时使用的空配置.
     */
    public static function disabled(): self
    {
        return self::fromConfig(['enabled' => false]);
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function getServiceName(): string
    {
        return $this->serviceName;
    }

    public function getServiceVersion(): ?string
    {
        return $this->serviceVersion;
    }

    public function getEndpoint(): string
    {
        return $this->endpoint;
    }

    public function getProtocol(): string
    {
        return $this->protocol;
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function getTimeoutMs(): int
    {
        return $this->timeoutMs;
    }

    public function isTracesEnabled(): bool
    {
        return $this->tracesEnabled;
    }

    public function isMetricsEnabled(): bool
    {
        return $this->metricsEnabled;
    }

    public function isLogsEnabled(): bool
    {
        return $this->logsEnabled;
    }

    /**
     * 任一 OTel 信号处于开启状态.
     *
     * 总开关开启时 traces/metrics 信号生效（各自开关再细分）；logs 信号
     * 独立于总开关，`application.otel.logs.enabled` 打开即开启。traces/metrics
     * 的原始开关默认为 true，只在总开关开启时有意义，因此不能纳入本判定。
     */
    public function isAnySignalEnabled(): bool
    {
        return $this->enabled || $this->logsEnabled;
    }

    /**
     * logs 信号的最低日志级别（Monolog 级别）.
     */
    public function getLogsLevel(): Level
    {
        return $this->logsLevel;
    }

    public function getSamplerArg(): float
    {
        return $this->samplerArg;
    }

    public function getMetricExportIntervalMs(): int
    {
        return $this->metricExportIntervalMs;
    }

    public function isDbEnabled(): bool
    {
        return $this->dbEnabled;
    }

    public function isRedisEnabled(): bool
    {
        return $this->redisEnabled;
    }

    public function isHttpServerEnabled(): bool
    {
        return $this->httpServerEnabled;
    }

    public function isHttpClientEnabled(): bool
    {
        return $this->httpClientEnabled;
    }

    public function isRpcEnabled(): bool
    {
        return $this->rpcEnabled;
    }

    /**
     * @param array<mixed> $config
     *
     * @return array<mixed> 配置节；不是数组时返回空数组
     */
    private static function section(array $config, string $name): array
    {
        $section = $config[$name] ?? null;

        return is_array($section) ? $section : [];
    }

    /**
     * 布尔字面量解析：与 helper 的 env_bool() 语义一致（大小写不敏感）.
     *
     * 真: 1 / true / on / yes；假: 0 / false / off / no / 空字符串。
     * 无法识别的字符串视为配置错误并抛出异常，而不是静默回落到默认值
     * （此前 'yes'/'on' 被当作 false，拼写错误也会被吞掉）。
     */
    private static function boolValue(mixed $value, bool $default): bool
    {
        if (null === $value) {
            return $default;
        }
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return 0 !== $value;
        }
        if (is_string($value)) {
            return match (strtolower(trim($value))) {
                '1', 'true', 'on', 'yes' => true,
                '0', 'false', 'off', 'no', '' => false,
                default => throw new OtelException(sprintf('Invalid boolean value "%s" for otel config, expected true/false/1/0/on/off/yes/no', $value)),
            };
        }

        return $default;
    }

    private static function stringValue(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return '' === $trimmed ? null : $trimmed;
    }

    /**
     * 解析 Monolog 级别名（大小写不敏感），未知级别抛配置异常.
     */
    private static function parseLevel(string $level): Level
    {
        try {
            // @phpstan-ignore argument.type (fromName 的 @param 是字面量联合，未知值由 match 抛 UnhandledMatchError)
            return Level::fromName($level);
        } catch (\UnhandledMatchError) {
            throw new OtelException(sprintf('Invalid log level "%s" for otel logs config, expected debug/info/notice/warning/error/critical/alert/emergency', $level));
        }
    }

    private static function intValue(mixed $value, int $default): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^\d+$/', trim($value))) {
            return (int) trim($value);
        }
        if (is_float($value)) {
            return (int) $value;
        }

        return $default;
    }

    private static function floatValue(mixed $value, float $default): float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (is_string($value) && is_numeric(trim($value))) {
            return (float) trim($value);
        }

        return $default;
    }

    /**
     * 解析 `key1=value1,key2=value2` 格式的 OTLP 头（与 OTel 规范的
     * OTEL_EXPORTER_OTLP_HEADERS 一致）.
     *
     * @return array<string, string>
     */
    private static function parseHeaders(mixed $value): array
    {
        $headers = [];
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if (is_string($key) && is_string($item) && '' !== $key) {
                    $headers[$key] = $item;
                }
            }

            return $headers;
        }
        if (!is_string($value) || '' === trim($value)) {
            return $headers;
        }
        foreach (explode(',', $value) as $pair) {
            $parts = explode('=', $pair, 2);
            if (2 === count($parts) && '' !== trim($parts[0])) {
                $headers[trim($parts[0])] = trim($parts[1]);
            }
        }

        return $headers;
    }
}
