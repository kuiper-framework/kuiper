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

namespace kuiper\otel\tests;

use kuiper\otel\OtelException;
use kuiper\otel\OtlpExporterFactory;
use kuiper\otel\TelemetryOptions;
use OpenTelemetry\API\Signals;
use OpenTelemetry\Contrib\Otlp\MetricExporter;
use OpenTelemetry\Contrib\Otlp\SpanExporter;
use PHPUnit\Framework\TestCase;

/**
 * OTLP/HTTP 导出地址的路径补全规则.
 *
 * 只构造导出器（不发送任何数据），因此不需要 Collector 服务。
 */
class OtlpExporterFactoryTest extends TestCase
{
    public function testTraceEndpointGetsTheDefaultSignalPath(): void
    {
        $factory = $this->createFactory('http://127.0.0.1:4318');

        $this->assertSame('http://127.0.0.1:4318/v1/traces', $this->resolve($factory, Signals::TRACE));
    }

    public function testMetricsEndpointGetsTheDefaultSignalPath(): void
    {
        $factory = $this->createFactory('http://127.0.0.1:4318');

        $this->assertSame('http://127.0.0.1:4318/v1/metrics', $this->resolve($factory, Signals::METRICS));
    }

    public function testTrailingSlashIsNormalizedBeforeAppendingThePath(): void
    {
        $factory = $this->createFactory('http://127.0.0.1:4318/');

        $this->assertSame('http://127.0.0.1:4318/v1/traces', $this->resolve($factory, Signals::TRACE));
    }

    /**
     * endpoint 显式带信号路径时，按信号替换末段：metrics 不能复用 traces 的地址.
     */
    public function testExplicitSignalPathIsReplacedPerSignal(): void
    {
        $factory = $this->createFactory('http://127.0.0.1:4318/v1/traces');

        $this->assertSame('http://127.0.0.1:4318/v1/traces', $this->resolve($factory, Signals::TRACE));
        $this->assertSame('http://127.0.0.1:4318/v1/metrics', $this->resolve($factory, Signals::METRICS));
    }

    public function testExplicitMetricsPathIsReplacedPerSignal(): void
    {
        $factory = $this->createFactory('http://127.0.0.1:4318/v1/metrics');

        $this->assertSame('http://127.0.0.1:4318/v1/metrics', $this->resolve($factory, Signals::METRICS));
        $this->assertSame('http://127.0.0.1:4318/v1/traces', $this->resolve($factory, Signals::TRACE));
    }

    /**
     * 用户自定义的路径（不是信号路径）原样使用，两个信号共用.
     */
    public function testCustomPathIsKeptAsIs(): void
    {
        $factory = $this->createFactory('http://127.0.0.1:4318/otlp');

        $this->assertSame('http://127.0.0.1:4318/otlp', $this->resolve($factory, Signals::TRACE));
        $this->assertSame('http://127.0.0.1:4318/otlp', $this->resolve($factory, Signals::METRICS));
    }

    public function testSignalPathLiteralInQueryIsNotReplaced(): void
    {
        // 此前用 strpos 在整个 URL 里定位路径，query 中的 /v1/traces 字面量
        // 会被误替换；path 段的替换必须精确限定在 path 上
        $factory = $this->createFactory('http://127.0.0.1:4318/otlp?redirect=/v1/traces');

        $this->assertSame(
            'http://127.0.0.1:4318/otlp?redirect=/v1/traces',
            $this->resolve($factory, Signals::METRICS)
        );
    }

    public function testSignalPathWithQueryIsReplacedOnlyInPath(): void
    {
        $factory = $this->createFactory('http://127.0.0.1:4318/v1/traces?token=abc');

        $this->assertSame(
            'http://127.0.0.1:4318/v1/metrics?token=abc',
            $this->resolve($factory, Signals::METRICS)
        );
    }

    public function testUnsupportedSignalThrows(): void
    {
        $factory = $this->createFactory('http://127.0.0.1:4318');

        $this->expectException(OtelException::class);
        $this->expectExceptionMessage('不支持的 OTLP 信号');
        $this->resolve($factory, 'profiles');
    }

    public function testLogsEndpointGetsTheDefaultSignalPath(): void
    {
        $factory = $this->createFactory('http://127.0.0.1:4318');

        $this->assertSame('http://127.0.0.1:4318/v1/logs', $this->resolve($factory, Signals::LOGS));
    }

    /**
     * endpoint 显式带 traces 路径时，logs 信号要换成自己的路径.
     */
    public function testExplicitSignalPathIsReplacedForLogs(): void
    {
        $factory = $this->createFactory('http://127.0.0.1:4318/v1/traces');

        $this->assertSame('http://127.0.0.1:4318/v1/logs', $this->resolve($factory, Signals::LOGS));
    }

    public function testCreateSpanExporterReturnsAnOtlpSpanExporter(): void
    {
        $factory = $this->createFactory('http://127.0.0.1:4318');

        $this->assertInstanceOf(SpanExporter::class, $factory->createSpanExporter());
    }

    public function testCreateMetricExporterReturnsAnOtlpMetricExporter(): void
    {
        $factory = $this->createFactory('http://127.0.0.1:4318');

        $this->assertInstanceOf(MetricExporter::class, $factory->createMetricExporter());
    }

    private function createFactory(string $endpoint): OtlpExporterFactory
    {
        $options = TelemetryOptions::fromConfig([
            'enabled' => true,
            'service_name' => 'demo',
            'exporter' => ['endpoint' => $endpoint],
        ]);

        return new OtlpExporterFactory($options);
    }

    /**
     * 导出地址的推导是工厂内部的私有逻辑，只能通过反射观察其结果.
     */
    private function resolve(OtlpExporterFactory $factory, string $signal): string
    {
        $method = new \ReflectionMethod($factory, 'resolveEndpoint');
        $method->setAccessible(true);

        return (string) $method->invoke($factory, $signal);
    }
}
