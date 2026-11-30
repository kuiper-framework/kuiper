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

use kuiper\otel\OtelException;
use kuiper\otel\TelemetryOptions;
use PHPUnit\Framework\TestCase;

class TelemetryOptionsTest extends TestCase
{
    public function testDefaultsAreDisabled(): void
    {
        $options = TelemetryOptions::fromConfig([]);

        $this->assertFalse($options->isEnabled());
        $this->assertSame('http://127.0.0.1:4318', $options->getEndpoint());
        $this->assertSame(TelemetryOptions::PROTOCOL_HTTP_PROTOBUF, $options->getProtocol());
        $this->assertTrue($options->isTracesEnabled());
        $this->assertTrue($options->isMetricsEnabled());
        $this->assertSame(1.0, $options->getSamplerArg());
        $this->assertSame(60000, $options->getMetricExportIntervalMs());
        $this->assertTrue($options->isDbEnabled());
        $this->assertTrue($options->isRedisEnabled());
        $this->assertTrue($options->isHttpServerEnabled());
        $this->assertTrue($options->isHttpClientEnabled());
    }

    public function testEnabledWithoutServiceNameThrows(): void
    {
        $this->expectException(OtelException::class);
        $this->expectExceptionMessage('service_name');
        TelemetryOptions::fromConfig(['enabled' => true]);
    }

    public function testUnsupportedProtocolThrows(): void
    {
        $this->expectException(OtelException::class);
        $this->expectExceptionMessage('http/protobuf');
        TelemetryOptions::fromConfig([
            'enabled' => true,
            'service_name' => 'app',
            'exporter' => ['protocol' => 'grpc'],
        ]);
    }

    public function testInvalidEndpointThrows(): void
    {
        $this->expectException(OtelException::class);
        $this->expectExceptionMessage('endpoint');
        TelemetryOptions::fromConfig([
            'enabled' => true,
            'service_name' => 'app',
            'exporter' => ['endpoint' => 'not a url'],
        ]);
    }

    public function testSamplerArgOutOfRangeThrows(): void
    {
        $this->expectException(OtelException::class);
        $this->expectExceptionMessage('sampler_arg');
        TelemetryOptions::fromConfig([
            'enabled' => true,
            'service_name' => 'app',
            'traces' => ['sampler_arg' => '1.5'],
        ]);
    }

    public function testInvalidExportIntervalThrows(): void
    {
        $this->expectException(OtelException::class);
        $this->expectExceptionMessage('export_interval_ms');
        TelemetryOptions::fromConfig([
            'enabled' => true,
            'service_name' => 'app',
            'metrics' => ['export_interval_ms' => 0],
        ]);
    }

    public function testParsesEnvStyleValues(): void
    {
        $options = TelemetryOptions::fromConfig([
            'enabled' => 'true',
            'service_name' => ' demo ',
            'service_version' => '1.2.3',
            'exporter' => [
                'endpoint' => 'http://collector:4318',
                'protocol' => 'http/protobuf',
                'headers' => 'authorization=Bearer token, x-team=kuiper',
                'timeout' => '5000',
            ],
            'traces' => ['enabled' => 'true', 'sampler_arg' => '0.25'],
            'metrics' => ['enabled' => 'false', 'export_interval_ms' => '5000'],
            'instrumentation' => [
                'db' => 'false',
                'redis' => 'true',
                'http_server' => '0',
                'http_client' => '1',
                'rpc' => 'false',
            ],
        ]);

        $this->assertTrue($options->isEnabled());
        $this->assertSame('demo', $options->getServiceName());
        $this->assertSame('1.2.3', $options->getServiceVersion());
        $this->assertSame('http://collector:4318', $options->getEndpoint());
        $this->assertSame([
            'authorization' => 'Bearer token',
            'x-team' => 'kuiper',
        ], $options->getHeaders());
        $this->assertSame(5000, $options->getTimeoutMs());
        $this->assertSame(0.25, $options->getSamplerArg());
        $this->assertSame(5000, $options->getMetricExportIntervalMs());
        $this->assertFalse($options->isMetricsEnabled());
        $this->assertFalse($options->isDbEnabled());
        $this->assertFalse($options->isHttpServerEnabled());
        $this->assertTrue($options->isHttpClientEnabled());
        $this->assertFalse($options->isRpcEnabled());
    }

    public function testDisabledFactory(): void
    {
        $options = TelemetryOptions::disabled();

        $this->assertFalse($options->isEnabled());
    }
}
