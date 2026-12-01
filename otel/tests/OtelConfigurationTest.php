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

use kuiper\helper\Config;
use kuiper\otel\event\FlushTelemetryOnRequest;
use kuiper\otel\middleware\TraceGuzzleRequest;
use kuiper\otel\middleware\TraceWebRequest;
use kuiper\otel\OtelConfiguration;
use kuiper\otel\OtelException;
use kuiper\otel\redis\RedisTracer;
use kuiper\otel\redis\TracingRedis;
use PHPUnit\Framework\TestCase;

/**
 * OtelConfiguration 的自动挂载行为.
 *
 * OTEL_ENABLED 关闭时不应产生任何埋点；打开时按配置把中间件/监听器挂到对应的配置节上。
 */
class OtelConfigurationTest extends TestCase
{
    private const ENV_NAMES = [
        'OTEL_ENABLED',
        'OTEL_SERVICE_NAME',
        'OTEL_SERVICE_VERSION',
        'OTEL_EXPORTER_OTLP_ENDPOINT',
        'OTEL_EXPORTER_OTLP_PROTOCOL',
        'OTEL_EXPORTER_OTLP_HEADERS',
        'OTEL_EXPORTER_OTLP_TIMEOUT',
        'OTEL_TRACES_ENABLED',
        'OTEL_SAMPLER_ARG',
        'OTEL_METRICS_ENABLED',
        'OTEL_METRIC_EXPORT_INTERVAL_MS',
        'OTEL_INSTRUMENTATION_DB_ENABLED',
        'OTEL_INSTRUMENTATION_REDIS_ENABLED',
        'OTEL_INSTRUMENTATION_HTTP_SERVER_ENABLED',
        'OTEL_INSTRUMENTATION_HTTP_CLIENT_ENABLED',
        'OTEL_INSTRUMENTATION_RPC_ENABLED',
    ];

    /**
     * @var array<string, array{0: mixed, 1: mixed, 2: mixed}>
     */
    private array $envBackup = [];

    protected function setUp(): void
    {
        foreach (self::ENV_NAMES as $name) {
            $this->envBackup[$name] = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)];
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $name => [$env, $server, $raw]) {
            unset($_ENV[$name], $_SERVER[$name]);
            if (null !== $env) {
                $_ENV[$name] = $env;
            }
            if (null !== $server) {
                $_SERVER[$name] = $server;
            }
            if (false !== $raw) {
                putenv($name.'='.$raw);
            }
        }
    }

    public function testDisabledByDefaultMountsNothing(): void
    {
        $config = $this->applyConfiguration();

        $this->assertSame([], $config->get('application.web.middleware', []));
        $this->assertSame([], $config->get('application.http_client.default.middleware', []));
        $this->assertSame([], $config->get('application.listeners', []));
        $this->assertNull($config->get('application.redis.class'));
        $this->assertNull($config->get('application.redis.tracer'));
    }

    public function testEnabledWithoutServiceNameThrows(): void
    {
        $_ENV['OTEL_ENABLED'] = 'true';

        $this->expectException(OtelException::class);
        $this->expectExceptionMessage('启用 OTel 必须配置 service_name');
        $this->applyConfiguration();
    }

    public function testEnabledAcceptsUpperCaseLiteral(): void
    {
        // 此前 'true' === env('OTEL_ENABLED') 大小写敏感，TRUE 会让整个
        // OTel 静默关闭且无任何日志
        $_ENV['OTEL_ENABLED'] = 'TRUE';
        $_ENV['OTEL_SERVICE_NAME'] = 'demo';

        $config = $this->applyConfiguration();

        $this->assertContains(TraceWebRequest::class, $config->get('application.web.middleware'));
    }

    public function testEnabledMountsWebMiddlewareInFront(): void
    {
        $_ENV['OTEL_ENABLED'] = 'true';
        $_ENV['OTEL_SERVICE_NAME'] = 'demo';

        $config = Config::create();
        $config->set('application.web.middleware', ['App\\Middleware\\Existing']);

        $this->applyConfiguration($config);

        // TraceWebRequest 必须插到最前面，保证下层 span 都挂在它下面
        $this->assertSame(
            [TraceWebRequest::class, 'App\\Middleware\\Existing'],
            $config->get('application.web.middleware')
        );
    }

    public function testEnabledMountsHttpClientMiddlewareAtTheEnd(): void
    {
        $_ENV['OTEL_ENABLED'] = 'true';
        $_ENV['OTEL_SERVICE_NAME'] = 'demo';

        $config = Config::create();
        $config->set('application.http_client.default.middleware', ['App\\Middleware\\Existing']);

        $this->applyConfiguration($config);

        $this->assertSame(
            ['App\\Middleware\\Existing', TraceGuzzleRequest::class],
            $config->get('application.http_client.default.middleware')
        );
    }

    public function testEnabledSwitchesRedisConnectionToTracingRedis(): void
    {
        $_ENV['OTEL_ENABLED'] = 'true';
        $_ENV['OTEL_SERVICE_NAME'] = 'demo';

        $config = $this->applyConfiguration();

        $this->assertSame(TracingRedis::class, $config->get('application.redis.class'));
        $this->assertSame(RedisTracer::class, $config->get('application.redis.tracer'));
    }

    public function testEnabledRegistersFlushListener(): void
    {
        $_ENV['OTEL_ENABLED'] = 'true';
        $_ENV['OTEL_SERVICE_NAME'] = 'demo';

        $config = $this->applyConfiguration();

        $this->assertContains(FlushTelemetryOnRequest::class, $config->get('application.listeners'));
    }

    public function testEnabledKeepsExistingListeners(): void
    {
        $_ENV['OTEL_ENABLED'] = 'true';
        $_ENV['OTEL_SERVICE_NAME'] = 'demo';

        $config = Config::create();
        $config->set('application.listeners', ['App\\Listener\\Existing']);

        $this->applyConfiguration($config);

        $this->assertSame(
            ['App\\Listener\\Existing', FlushTelemetryOnRequest::class],
            $config->get('application.listeners')
        );
    }

    public function testMountingIsIdempotent(): void
    {
        $_ENV['OTEL_ENABLED'] = 'true';
        $_ENV['OTEL_SERVICE_NAME'] = 'demo';

        $config = Config::create();
        $config->set('application.web.middleware', ['App\\Middleware\\Existing']);
        $config->set('application.http_client.default.middleware', ['App\\Middleware\\Existing']);
        $config->set('application.listeners', ['App\\Listener\\Existing']);

        $this->applyConfiguration($config);
        $this->applyConfiguration($config);

        $this->assertSame(
            [TraceWebRequest::class, 'App\\Middleware\\Existing'],
            $config->get('application.web.middleware')
        );
        $this->assertSame(
            ['App\\Middleware\\Existing', TraceGuzzleRequest::class],
            $config->get('application.http_client.default.middleware')
        );
        $this->assertSame(
            ['App\\Listener\\Existing', FlushTelemetryOnRequest::class],
            $config->get('application.listeners')
        );
    }

    public function testHttpServerInstrumentationCanBeDisabled(): void
    {
        $_ENV['OTEL_ENABLED'] = 'true';
        $_ENV['OTEL_SERVICE_NAME'] = 'demo';
        $_ENV['OTEL_INSTRUMENTATION_HTTP_SERVER_ENABLED'] = 'false';

        $config = $this->applyConfiguration();

        $this->assertSame([], $config->get('application.web.middleware', []));
    }

    public function testHttpClientInstrumentationCanBeDisabled(): void
    {
        $_ENV['OTEL_ENABLED'] = 'true';
        $_ENV['OTEL_SERVICE_NAME'] = 'demo';
        $_ENV['OTEL_INSTRUMENTATION_HTTP_CLIENT_ENABLED'] = 'false';

        $config = $this->applyConfiguration();

        $this->assertSame([], $config->get('application.http_client.default.middleware', []));
    }

    public function testRedisInstrumentationCanBeDisabled(): void
    {
        $_ENV['OTEL_ENABLED'] = 'true';
        $_ENV['OTEL_SERVICE_NAME'] = 'demo';
        $_ENV['OTEL_INSTRUMENTATION_REDIS_ENABLED'] = 'false';

        $config = $this->applyConfiguration();

        $this->assertNull($config->get('application.redis.class'));
        $this->assertNull($config->get('application.redis.tracer'));
    }

    public function testExporterEndpointIsReadFromEnvironment(): void
    {
        $_ENV['OTEL_ENABLED'] = 'true';
        $_ENV['OTEL_SERVICE_NAME'] = 'demo';
        $_ENV['OTEL_EXPORTER_OTLP_ENDPOINT'] = 'http://collector:4318';

        $config = $this->applyConfiguration();

        $this->assertSame('http://collector:4318', $config->get('application.otel.exporter.endpoint'));
        $this->assertSame('demo', $config->get('application.otel.service_name'));
    }

    private function applyConfiguration(?Config $config = null): Config
    {
        $config ??= Config::create();
        $configuration = new OtelConfiguration();
        $configuration->setConfig($config);
        $configuration->getDefinitions();

        return $config;
    }
}
