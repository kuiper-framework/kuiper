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

use DI\Attribute\Inject;
use kuiper\di\attribute\Bean;
use kuiper\di\attribute\ConditionalOnClass;
use kuiper\di\attribute\ConditionalOnProperty;
use kuiper\di\attribute\Configuration;
use kuiper\di\DefinitionConfiguration;
use kuiper\helper\ConfigAwareInterface;
use kuiper\helper\ConfigAwareTrait;

use function kuiper\helper\env;

use kuiper\otel\event\FlushTelemetryOnRequest;
use kuiper\otel\event\TraceDbQuery;
use kuiper\otel\middleware\TraceGuzzleRequest;
use kuiper\otel\middleware\TraceRpcClient;
use kuiper\otel\middleware\TraceRpcServer;
use kuiper\otel\middleware\TraceWebRequest;
use kuiper\otel\redis\RedisTracer;
use kuiper\otel\redis\TracingRedis;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;

/**
 * OpenTelemetry（metrics + trace）模块配置.
 *
 * 从环境变量读取默认值合并到 `application.otel`，并按需把埋点挂到
 * web 中间件链、HTTP 客户端中间件链、RPC 中间件链和数据库事件上。
 * 未设置 `OTEL_ENABLED=true` 时所有 Bean 都不生效，零开销。
 */
#[Configuration]
#[ConditionalOnClass(TraceContextPropagator::class)]
class OtelConfiguration implements DefinitionConfiguration, ConfigAwareInterface
{
    use ConfigAwareTrait;

    public function getDefinitions(): array
    {
        $this->config->mergeWhenAbsent([
            'application' => [
                'otel' => [
                    'enabled' => 'true' === env('OTEL_ENABLED', 'false'),
                    'service_name' => env('OTEL_SERVICE_NAME'),
                    'service_version' => env('OTEL_SERVICE_VERSION'),
                    'exporter' => [
                        'endpoint' => env('OTEL_EXPORTER_OTLP_ENDPOINT', 'http://127.0.0.1:4318'),
                        'protocol' => env('OTEL_EXPORTER_OTLP_PROTOCOL', TelemetryOptions::PROTOCOL_HTTP_PROTOBUF),
                        'headers' => env('OTEL_EXPORTER_OTLP_HEADERS'),
                        'timeout' => (int) env('OTEL_EXPORTER_OTLP_TIMEOUT', '10000'),
                    ],
                    'traces' => [
                        'enabled' => 'true' === env('OTEL_TRACES_ENABLED', 'true'),
                        'sampler_arg' => (float) env('OTEL_SAMPLER_ARG', '1.0'),
                    ],
                    'metrics' => [
                        'enabled' => 'true' === env('OTEL_METRICS_ENABLED', 'true'),
                        'export_interval_ms' => (int) env('OTEL_METRIC_EXPORT_INTERVAL_MS', '60000'),
                    ],
                    'instrumentation' => [
                        'db' => 'true' === env('OTEL_INSTRUMENTATION_DB_ENABLED', 'true'),
                        'redis' => 'true' === env('OTEL_INSTRUMENTATION_REDIS_ENABLED', 'true'),
                        'http_server' => 'true' === env('OTEL_INSTRUMENTATION_HTTP_SERVER_ENABLED', 'true'),
                        'http_client' => 'true' === env('OTEL_INSTRUMENTATION_HTTP_CLIENT_ENABLED', 'true'),
                        'rpc' => 'true' === env('OTEL_INSTRUMENTATION_RPC_ENABLED', 'true'),
                    ],
                ],
            ],
        ]);

        /** @var array<mixed> $otelConfig */
        $otelConfig = $this->config->get('application.otel', []);
        $options = TelemetryOptions::fromConfig($otelConfig);
        if ($options->isEnabled()) {
            if ($options->isHttpServerEnabled()) {
                $this->prependWebMiddleware(TraceWebRequest::class);
            }
            if ($options->isHttpClientEnabled()) {
                $this->pushHttpClientMiddleware(TraceGuzzleRequest::class);
            }
            if ($options->isRpcEnabled()) {
                $this->pushRpcMiddleware(TraceRpcClient::class);
                $this->pushRpcServerMiddleware(TraceRpcServer::class);
            }
            if ($options->isDbEnabled()) {
                // 事件监听器通过 application.listeners 注册（EventConfiguration 负责装配）
                $this->appendListener(TraceDbQuery::class);
            }
            if ($options->isRedisEnabled()) {
                $this->enableRedisTracing();
            }
            // 请求生命周期事件：请求结束时冲刷 span 与指标
            $this->appendListener(FlushTelemetryOnRequest::class);
        }

        return [];
    }

    /**
     * OTel 运行时：构建 Provider、设置静态实例，并在进程结束时冲刷.
     *
     * @param array<mixed>|null $config `application.otel` 配置节
     */
    #[Bean]
    public function telemetry(#[Inject('application.otel')] ?array $config): Telemetry
    {
        $options = TelemetryOptions::fromConfig(is_array($config) ? $config : []);
        $propagator = TraceContextPropagator::getInstance();
        if (!$options->isEnabled()) {
            $telemetry = new Telemetry(false, null, null, null, $propagator, false, false);
            Telemetry::setInstance($telemetry);

            return $telemetry;
        }

        $providerFactory = new ProviderFactory();
        $resource = $providerFactory->createResource($options);
        $meterProvider = null;
        $metricScheduler = null;
        if ($options->isMetricsEnabled()) {
            $pipeline = $providerFactory->createMeterPipeline($options, $resource);
            $meterProvider = $pipeline->meterProvider;
            $metricScheduler = new MetricScheduler($pipeline->metricReader, $options->getMetricExportIntervalMs());
        }
        $tracerProvider = $providerFactory->createTracerProvider($options, $resource, $meterProvider);

        $telemetry = new Telemetry(
            true,
            $tracerProvider,
            $meterProvider,
            $metricScheduler,
            $propagator,
            $options->isTracesEnabled(),
            $options->isMetricsEnabled()
        );
        Telemetry::setInstance($telemetry);

        // 请求/进程结束时冲刷缓冲的 span 与指标
        register_shutdown_function(static function () use ($telemetry): void {
            $telemetry->shutdown();
        });

        return $telemetry;
    }

    #[Bean]
    #[ConditionalOnProperty('application.otel.enabled', hasValue: true)]
    public function telemetryMetrics(Telemetry $telemetry): TelemetryMetrics
    {
        return new TelemetryMetrics($telemetry, $telemetry->getMetricScheduler());
    }

    #[Bean]
    #[ConditionalOnProperty('application.otel.enabled', hasValue: true)]
    #[ConditionalOnProperty('application.otel.instrumentation.db', hasValue: true)]
    public function traceDbQuery(Telemetry $telemetry, TelemetryMetrics $metrics): TraceDbQuery
    {
        return new TraceDbQuery($telemetry, $metrics);
    }

    /**
     * 请求结束时冲刷 span 与指标（常驻进程里 PHP 没有定时线程，不冲刷数据会滞留到进程退出）.
     */
    #[Bean]
    #[ConditionalOnProperty('application.otel.enabled', hasValue: true)]
    public function flushTelemetryOnRequest(Telemetry $telemetry): FlushTelemetryOnRequest
    {
        return new FlushTelemetryOnRequest($telemetry);
    }

    /**
     * @param array<mixed>|null $redisConfig `application.redis` 配置节
     */
    #[Bean]
    #[ConditionalOnProperty('application.otel.enabled', hasValue: true)]
    #[ConditionalOnProperty('application.otel.instrumentation.redis', hasValue: true)]
    public function redisTracer(
        Telemetry $telemetry,
        TelemetryMetrics $metrics,
        #[Inject('application.redis')]
        ?array $redisConfig,
    ): RedisTracer {
        $host = is_array($redisConfig) && isset($redisConfig['host']) && is_string($redisConfig['host'])
            ? $redisConfig['host'] : 'localhost';
        $port = is_array($redisConfig) && isset($redisConfig['port']) && is_numeric($redisConfig['port'])
            ? (int) $redisConfig['port'] : 6379;

        return new RedisTracer($telemetry, $metrics, $host, $port);
    }

    #[Bean]
    #[ConditionalOnProperty('application.otel.enabled', hasValue: true)]
    #[ConditionalOnProperty('application.otel.instrumentation.http_server', hasValue: true)]
    public function traceWebRequest(Telemetry $telemetry, TelemetryMetrics $metrics): TraceWebRequest
    {
        return new TraceWebRequest($telemetry, $metrics);
    }

    #[Bean]
    #[ConditionalOnProperty('application.otel.enabled', hasValue: true)]
    #[ConditionalOnProperty('application.otel.instrumentation.http_client', hasValue: true)]
    public function traceGuzzleRequest(Telemetry $telemetry, TelemetryMetrics $metrics): TraceGuzzleRequest
    {
        return new TraceGuzzleRequest($telemetry, $metrics);
    }

    #[Bean]
    #[ConditionalOnProperty('application.otel.enabled', hasValue: true)]
    #[ConditionalOnProperty('application.otel.instrumentation.rpc', hasValue: true)]
    public function traceRpcClient(Telemetry $telemetry, TelemetryMetrics $metrics): TraceRpcClient
    {
        return new TraceRpcClient($telemetry, $metrics);
    }

    #[Bean]
    #[ConditionalOnProperty('application.otel.enabled', hasValue: true)]
    #[ConditionalOnProperty('application.otel.instrumentation.rpc', hasValue: true)]
    public function traceRpcServer(Telemetry $telemetry, TelemetryMetrics $metrics): TraceRpcServer
    {
        return new TraceRpcServer($telemetry, $metrics);
    }

    /**
     * Redis 命令埋点：把 `application.redis` 配置节切到带 span 的连接类.
     *
     * 与中间件挂载同机制（配置驱动）：`CacheConfiguration` 只按配置装配，
     * 不在运行时探测 `RedisTracer` Bean 是否存在——PHP-DI 的 `has()` 对
     * 「可被自动装配解析的类」同样返回 true，探测后再 `get()` 会因为
     * RedisTracer 的标量构造参数无法推断而抛 InvalidDefinition。
     *
     * 写入两个键：
     * - `class`：连接类，`TracingRedis` 继承 `\Redis`，缓存驱动无需改动；
     * - `tracer`：埋点器类名，由 `CacheConfiguration` 显式取回并注入连接。
     *
     * 只有启用埋点时才会写入这两个键——未启用时不会创建任何埋点对象（零开销）。
     */
    private function enableRedisTracing(): void
    {
        $this->config->set('application.redis.class', TracingRedis::class);
        $this->config->set('application.redis.tracer', RedisTracer::class);
    }

    /**
     * 把数据库监听器追加到 `application.listeners`（幂等，去重）.
     */
    private function appendListener(string $listenerClass): void
    {
        /** @var array<mixed> $listeners */
        $listeners = $this->config->get('application.listeners', []);
        $listeners = is_array($listeners) ? $listeners : [];
        if (in_array($listenerClass, $listeners, true)) {
            return;
        }
        $listeners[] = $listenerClass;
        $this->config->set('application.listeners', $listeners);
    }

    /**
     * 把 SERVER span 中间件插到 web 中间件链最前面（最外层），
     * 保证 DB/Redis/HTTP 出站 span 都挂在它下面.
     */
    private function prependWebMiddleware(string $middlewareClass): void
    {
        /** @var array<mixed> $middlewares */
        $middlewares = $this->config->get('application.web.middleware', []);
        $middlewares = is_array($middlewares) ? $middlewares : [];
        if (in_array($middlewareClass, $middlewares, true)) {
            return;
        }
        array_unshift($middlewares, $middlewareClass);
        $this->config->set('application.web.middleware', $middlewares);
    }

    /**
     * 给默认 HTTP 客户端挂 CLIENT span 中间件.
     */
    private function pushHttpClientMiddleware(string $middlewareClass): void
    {
        /** @var array<mixed> $httpClientConfig */
        $httpClientConfig = $this->config->get('application.http_client', []);
        $httpClientConfig = is_array($httpClientConfig) ? $httpClientConfig : [];
        $default = $httpClientConfig['default'] ?? [];
        $default = is_array($default) ? $default : [];
        /** @var array<mixed> $middlewares */
        $middlewares = $default['middleware'] ?? [];
        $middlewares = is_array($middlewares) ? $middlewares : [];
        if (in_array($middlewareClass, $middlewares, true)) {
            return;
        }
        $middlewares[] = $middlewareClass;
        $default['middleware'] = $middlewares;
        $httpClientConfig['default'] = $default;
        $this->config->set('application.http_client', $httpClientConfig);
    }

    /**
     * 给默认 RPC 客户端挂 CLIENT span 中间件.
     */
    private function pushRpcMiddleware(string $middlewareClass): void
    {
        /** @var array<mixed> $rpcConfig */
        $rpcConfig = $this->config->get('application.rpc', []);
        $rpcConfig = is_array($rpcConfig) ? $rpcConfig : [];
        $default = $rpcConfig['default'] ?? [];
        $default = is_array($default) ? $default : [];
        /** @var array<mixed> $middlewares */
        $middlewares = $default['middlewares'] ?? [];
        $middlewares = is_array($middlewares) ? $middlewares : [];
        if (in_array($middlewareClass, $middlewares, true)) {
            return;
        }
        $middlewares[] = $middlewareClass;
        $default['middlewares'] = $middlewares;
        $rpcConfig['default'] = $default;
        $this->config->set('application.rpc', $rpcConfig);
    }

    /**
     * 给 RPC 服务端挂 SERVER span 中间件（最外层）.
     */
    private function pushRpcServerMiddleware(string $middlewareClass): void
    {
        /** @var array<mixed> $rpcConfig */
        $rpcConfig = $this->config->get('application.rpc', []);
        $rpcConfig = is_array($rpcConfig) ? $rpcConfig : [];
        $server = $rpcConfig['server'] ?? [];
        $server = is_array($server) ? $server : [];
        /** @var array<mixed> $middlewares */
        $middlewares = $server['middleware'] ?? [];
        $middlewares = is_array($middlewares) ? $middlewares : [];
        if (in_array($middlewareClass, $middlewares, true)) {
            return;
        }
        array_unshift($middlewares, $middlewareClass);
        $server['middleware'] = $middlewares;
        $rpcConfig['server'] = $server;
        $this->config->set('application.rpc', $rpcConfig);
    }
}
