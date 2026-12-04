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
use GuzzleHttp\Promise\PromiseInterface;
use kuiper\di\attribute\Bean;
use kuiper\di\attribute\ConditionalOnClass;
use kuiper\di\attribute\ConditionalOnProperty;
use kuiper\di\attribute\Configuration;
use kuiper\di\DefinitionConfiguration;
use kuiper\helper\ConfigAwareInterface;
use kuiper\helper\ConfigAwareTrait;

use function kuiper\helper\env;
use function kuiper\helper\env_bool;

use kuiper\otel\event\FlushTelemetryOnRequest;
use kuiper\otel\log\OtelLogHandler;
use kuiper\otel\middleware\TraceGuzzleRequest;
use kuiper\otel\middleware\TraceWebRequest;
use kuiper\otel\redis\RedisTracer;
use kuiper\otel\redis\TracingRedis;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\SDK\Logs\LoggerProviderInterface;

/**
 * OpenTelemetry（traces + metrics + logs）模块配置.
 *
 * 从环境变量读取默认值合并到 `application.otel`，并按需把埋点挂到
 * web 中间件链、HTTP 客户端中间件链、RPC 中间件链和数据库事件上。
 * 总开关 `application.otel.enabled` 控制 traces/metrics 信号与全部埋点；
 * logs 信号独立于总开关，`application.otel.logs.enabled` 单独开启即可
 * 导出日志。两个开关都关闭时所有 Bean 都不生效，零开销。
 */
#[Configuration]
#[ConditionalOnClass(TraceContextPropagator::class)]
class OtelConfiguration implements DefinitionConfiguration, ConfigAwareInterface
{
    use ConfigAwareTrait;

    /**
     * 合并环境变量默认值并挂载埋点.
     *
     * 注意：本方法在容器构建期被 ConfigurationDefinitionLoader 调用，
     * 除了返回定义（本配置类的 Bean 由 #[Bean] 方法单独声明，返回空数组）
     * 外还会写回 application.* 配置（web/http_client 中间件链、redis 连接
     * 类、事件监听器），见 mountInstrumentation()。
     *
     * @return array<mixed>
     */
    public function getDefinitions(): array
    {
        $this->config->mergeWhenAbsent([
            'application' => [
                'otel' => [
                    // env_bool 大小写不敏感并对非法值抛异常；此前 'true' === env(...)
                    // 使 OTEL_ENABLED=TRUE 这类写法静默关闭全部可观测性
                    'enabled' => env_bool('OTEL_ENABLED', false),
                    'service_name' => env('OTEL_SERVICE_NAME'),
                    'service_version' => env('OTEL_SERVICE_VERSION'),
                    'exporter' => [
                        'endpoint' => env('OTEL_EXPORTER_OTLP_ENDPOINT', 'http://127.0.0.1:4318'),
                        'protocol' => env('OTEL_EXPORTER_OTLP_PROTOCOL', TelemetryOptions::PROTOCOL_HTTP_PROTOBUF),
                        'headers' => env('OTEL_EXPORTER_OTLP_HEADERS'),
                        'timeout' => (int) env('OTEL_EXPORTER_OTLP_TIMEOUT', '10000'),
                    ],
                    'traces' => [
                        'enabled' => env_bool('OTEL_TRACES_ENABLED', true),
                        'sampler_arg' => (float) env('OTEL_SAMPLER_ARG', '1.0'),
                    ],
                    'metrics' => [
                        'enabled' => env_bool('OTEL_METRICS_ENABLED', true),
                        'export_interval_ms' => (int) env('OTEL_METRIC_EXPORT_INTERVAL_MS', '60000'),
                    ],
                    'logs' => [
                        'enabled' => env_bool('OTEL_LOGS_ENABLED', false),
                        'level' => env('OTEL_LOGS_LEVEL', 'warning'),
                    ],
                    'instrumentation' => [
                        'db' => env_bool('OTEL_INSTRUMENTATION_DB_ENABLED', true),
                        'redis' => env_bool('OTEL_INSTRUMENTATION_REDIS_ENABLED', true),
                        'http_server' => env_bool('OTEL_INSTRUMENTATION_HTTP_SERVER_ENABLED', true),
                        'http_client' => env_bool('OTEL_INSTRUMENTATION_HTTP_CLIENT_ENABLED', true),
                        'rpc' => env_bool('OTEL_INSTRUMENTATION_RPC_ENABLED', true),
                    ],
                ],
            ],
        ]);

        /** @var array<mixed> $otelConfig */
        $otelConfig = $this->config->get('application.otel', []);
        $this->mountInstrumentation(TelemetryOptions::fromConfig($otelConfig));

        return [];
    }

    /**
     * 按配置把埋点挂到中间件链/redis 连接/监听器上（写回 application.* 配置）.
     *
     * traces/metrics 的埋点挂在总开关下；logs 信号独立于总开关，但同样需要
     * 请求结束时的冲刷监听器（批量处理器在 PHP 里不会自动导出）。
     */
    private function mountInstrumentation(TelemetryOptions $options): void
    {
        if (!$options->isAnySignalEnabled()) {
            return;
        }
        if ($options->isEnabled()) {
            if ($options->isHttpServerEnabled()) {
                $this->prependWebMiddleware(TraceWebRequest::class);
            }
            // guzzlehttp/promises 是可选依赖（suggest）：TraceGuzzleRequest 是 Guzzle handler
            // 中间件，只应在 Guzzle 存在时挂进 http_client 中间件链，否则配置里会留下一个
            // 无法执行的类名（虽然链本身也只有装了 guzzle 才会被消费）。
            // PromiseInterface 是接口，须用 interface_exists() 探测
            if ($options->isHttpClientEnabled() && interface_exists(PromiseInterface::class)) {
                $this->pushHttpClientMiddleware(TraceGuzzleRequest::class);
            }
            if ($options->isRedisEnabled()) {
                $this->enableRedisTracing();
            }
        }
        // 请求生命周期事件：请求结束时冲刷 span、指标与日志
        $this->appendListener(FlushTelemetryOnRequest::class);
    }

    /**
     * OTel 运行时：构建 Provider、设置静态实例，并在进程结束时冲刷.
     *
     * 总开关只控制 traces/metrics 信号的 Provider；logs 信号独立于总开关
     * （application.otel.logs.enabled 单独开启时仅创建 LoggerProvider，
     * traces/metrics 不产生任何 OTLP 流量）。
     *
     * @param array<mixed>|null $config `application.otel` 配置节
     */
    #[Bean]
    public function telemetry(#[Inject('application.otel')] ?array $config): Telemetry
    {
        $options = TelemetryOptions::fromConfig(is_array($config) ? $config : []);
        $propagator = TraceContextPropagator::getInstance();
        if (!$options->isAnySignalEnabled()) {
            $telemetry = new Telemetry(false, null, null, null, $propagator, false, false);
            Telemetry::setInstance($telemetry);

            return $telemetry;
        }

        $providerFactory = new ProviderFactory();
        $resource = $providerFactory->createResource($options);
        $tracerProvider = null;
        $meterProvider = null;
        $metricScheduler = null;
        if ($options->isEnabled()) {
            if ($options->isMetricsEnabled()) {
                $pipeline = $providerFactory->createMeterPipeline($options, $resource);
                $meterProvider = $pipeline->meterProvider;
                $metricScheduler = new MetricScheduler($pipeline->metricReader, $options->getMetricExportIntervalMs());
            }
            $tracerProvider = $providerFactory->createTracerProvider($options, $resource, $meterProvider);
        }
        $loggerProvider = null;
        if ($options->isLogsEnabled()) {
            $loggerProvider = $providerFactory->createLoggerProvider($options, $resource);
        }

        $telemetry = new Telemetry(
            $options->isEnabled(),
            $tracerProvider,
            $meterProvider,
            $metricScheduler,
            $propagator,
            $options->isEnabled() && $options->isTracesEnabled(),
            $options->isEnabled() && $options->isMetricsEnabled(),
            $loggerProvider,
            $options->isLogsEnabled()
        );
        Telemetry::setInstance($telemetry);

        // 请求/进程结束时冲刷缓冲的 span、指标与日志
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

    /**
     * logs 信号的 LoggerProvider（批量处理器 + OTLP 导出）.
     *
     * Provider 由 Telemetry 持有，冲刷（请求结束/进程退出）统一走 Telemetry::flush()。
     *
     * 装配条件只认 logs 信号：logs 独立于总开关，只开
     * `application.otel.logs.enabled` 时 Provider 也要就位——否则
     * kuiper/logger 自动挂载的 'otel' handler 解析不到 Provider，
     * get(LoggerInterface) 会抛 InvalidDefinition（TODO #53）。
     */
    #[Bean]
    #[ConditionalOnProperty('application.otel.logs.enabled', hasValue: true)]
    public function loggerProvider(Telemetry $telemetry): LoggerProviderInterface
    {
        $provider = $telemetry->getLoggerProvider();
        if (null === $provider) {
            throw new OtelException('OTel logs 已启用，但 LoggerProvider 未创建');
        }

        return $provider;
    }

    /**
     * 把 Monolog 日志转发到 OTel logs 信号的 handler.
     *
     * Bean 名即类名（kuiper\otel\log\OtelLogHandler）：kuiper/logger 的 'otel'
     * handler 类型按该类名从容器取，logger 包因此无需依赖本包。
     *
     * @param array<mixed>|null $config `application.otel` 配置节
     */
    #[Bean]
    #[ConditionalOnProperty('application.otel.logs.enabled', hasValue: true)]
    public function otelLogHandler(
        LoggerProviderInterface $loggerProvider,
        #[Inject('application.otel')]
        ?array $config,
    ): OtelLogHandler {
        $options = TelemetryOptions::fromConfig(is_array($config) ? $config : []);

        return new OtelLogHandler($loggerProvider, $options->getLogsLevel());
    }

    /**
     * 请求结束时冲刷 span、指标与日志（常驻进程里 PHP 没有定时线程，不冲刷数据会滞留到进程退出）.
     *
     * Bean 不带条件：logs 信号独立于总开关，只导出日志时也要有冲刷监听器。
     * 监听器本身只在有信号开启时才被挂到 application.listeners（见
     * mountInstrumentation），两个开关都关时该 Bean 不会被实例化，零开销。
     */
    #[Bean]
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
}
