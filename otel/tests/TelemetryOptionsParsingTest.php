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
use kuiper\otel\TelemetryOptions;
use PHPUnit\Framework\TestCase;

/**
 * TelemetryOptions 配置解析的边界行为（补充 TelemetryOptionsTest 未覆盖的分支）.
 */
class TelemetryOptionsParsingTest extends TestCase
{
    public function testServiceNameFallsBackToUnknownServiceWhenDisabled(): void
    {
        $options = TelemetryOptions::fromConfig([]);

        $this->assertFalse($options->isEnabled());
        $this->assertSame('unknown_service', $options->getServiceName());
        $this->assertNull($options->getServiceVersion());
    }

    public function testNonStringServiceNameIsRejectedWhenEnabled(): void
    {
        $this->expectException(OtelException::class);
        $this->expectExceptionMessage('service_name');

        TelemetryOptions::fromConfig(['enabled' => true, 'service_name' => 123]);
    }

    public function testBooleanParsingAcceptsCommonLiterals(): void
    {
        // 原断言固化了缺陷：'yes' 只因不在旧的白名单（'true'/'1'）里而被
        // 当作 false；现在与 env_bool() 同一套字面量表，'yes'/'on' 为真
        $options = TelemetryOptions::fromConfig([
            'traces' => ['enabled' => 'yes'],
            'metrics' => ['enabled' => '1'],
        ]);

        $this->assertTrue($options->isTracesEnabled());
        $this->assertTrue($options->isMetricsEnabled());
    }

    public function testUnrecognizedBooleanLiteralThrows(): void
    {
        // 拼写错误（如 'ture'）此前被静默当作 default，配置错误被吞
        $this->expectException(OtelException::class);
        $this->expectExceptionMessage('Invalid boolean value');
        TelemetryOptions::fromConfig([
            'traces' => ['enabled' => 'ture'],
        ]);
    }

    public function testIntegerBooleansAreConverted(): void
    {
        $options = TelemetryOptions::fromConfig([
            'traces' => ['enabled' => 0],
            'metrics' => ['enabled' => 1],
        ]);

        $this->assertFalse($options->isTracesEnabled());
        $this->assertTrue($options->isMetricsEnabled());
    }

    public function testTimeoutDefaultsToTenSeconds(): void
    {
        $options = TelemetryOptions::fromConfig([]);

        $this->assertSame(10000, $options->getTimeoutMs());
    }

    public function testSamplerArgBoundariesAreAccepted(): void
    {
        $low = TelemetryOptions::fromConfig(['traces' => ['sampler_arg' => 0.0]]);
        $high = TelemetryOptions::fromConfig(['traces' => ['sampler_arg' => 1.0]]);

        $this->assertSame(0.0, $low->getSamplerArg());
        $this->assertSame(1.0, $high->getSamplerArg());
    }

    public function testNegativeSamplerArgThrows(): void
    {
        $this->expectException(OtelException::class);
        $this->expectExceptionMessage('sampler_arg');

        TelemetryOptions::fromConfig(['traces' => ['sampler_arg' => -0.1]]);
    }

    public function testNegativeExportIntervalThrows(): void
    {
        $this->expectException(OtelException::class);
        $this->expectExceptionMessage('export_interval_ms');

        TelemetryOptions::fromConfig(['metrics' => ['export_interval_ms' => -1]]);
    }

    public function testNonArraySectionsAreIgnored(): void
    {
        $options = TelemetryOptions::fromConfig([
            'traces' => 'not-a-section',
            'metrics' => 'not-a-section',
            'instrumentation' => 'not-a-section',
            'exporter' => 'not-a-section',
        ]);

        $this->assertTrue($options->isTracesEnabled());
        $this->assertTrue($options->isMetricsEnabled());
        $this->assertTrue($options->isDbEnabled());
        $this->assertSame('http://127.0.0.1:4318', $options->getEndpoint());
    }

    public function testHeadersCanBeGivenAsArray(): void
    {
        $options = TelemetryOptions::fromConfig([
            'exporter' => ['headers' => ['authorization' => 'Bearer token']],
        ]);

        $this->assertSame(['authorization' => 'Bearer token'], $options->getHeaders());
    }

    public function testHeaderStringKeepsEqualsSignInsideTheValue(): void
    {
        $options = TelemetryOptions::fromConfig([
            'exporter' => ['headers' => 'authorization=Bearer a=b'],
        ]);

        $this->assertSame(['authorization' => 'Bearer a=b'], $options->getHeaders());
    }

    public function testEmptyHeaderStringYieldsNoHeaders(): void
    {
        $options = TelemetryOptions::fromConfig([
            'exporter' => ['headers' => '   '],
        ]);

        $this->assertSame([], $options->getHeaders());
    }

    public function testInstrumentationFlagsAreAllExposed(): void
    {
        $options = TelemetryOptions::fromConfig([
            'instrumentation' => [
                'db' => 'false',
                'redis' => 'false',
                'http_server' => 'false',
                'http_client' => 'false',
                'rpc' => 'false',
            ],
        ]);

        $this->assertFalse($options->isDbEnabled());
        $this->assertFalse($options->isRedisEnabled());
        $this->assertFalse($options->isHttpServerEnabled());
        $this->assertFalse($options->isHttpClientEnabled());
        $this->assertFalse($options->isRpcEnabled());
    }
}
