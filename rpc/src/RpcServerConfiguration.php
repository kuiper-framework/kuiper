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

namespace kuiper\rpc;

use DI\Attribute\Inject;

use function DI\autowire;
use function DI\factory;

use kuiper\di\attribute\Bean;
use kuiper\di\attribute\ConditionalOnClass;
use kuiper\di\attribute\Configuration;
use kuiper\di\ComponentCollection;
use kuiper\di\DefinitionConfiguration;
use kuiper\helper\ConfigAwareInterface;
use kuiper\helper\ConfigAwareTrait;

use function kuiper\helper\env;
use function kuiper\helper\env_bool;

use kuiper\logger\LoggerConfiguration;
use kuiper\logger\LoggerFactoryInterface;
use kuiper\otel\Telemetry;
use kuiper\otel\TelemetryMetrics;
use kuiper\reflection\ReflectionDocBlockFactoryInterface;
use kuiper\rpc\attribute\RpcService;
use kuiper\rpc\codec\CodecRegistry;
use kuiper\rpc\codec\ErrorDataEncoderInterface;
use kuiper\rpc\codec\HttpJsonRpcCodec;
use kuiper\rpc\codec\JsonErrorDataEncoder;
use kuiper\rpc\codec\PhpSerializeErrorDataEncoder;
use kuiper\rpc\codec\TarsHttpJsonRpcCodec;
use kuiper\rpc\codec\TcpJsonRpcCodec;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\middleware\MiddlewareInterface;
use kuiper\rpc\otel\RpcTraceSupport;
use kuiper\rpc\otel\TraceRpcServer;
use kuiper\rpc\server\DefaultRpcServerResponseFactory;
use kuiper\rpc\server\InMemoryServiceRegistry;
use kuiper\rpc\server\JsonRpcHttpApplication;
use kuiper\rpc\server\JsonRpcHttpRequestHandler;
use kuiper\rpc\server\middleware\AccessLog;
use kuiper\rpc\server\RpcArgumentResolver;
use kuiper\rpc\server\RpcServer;
use kuiper\rpc\server\RpcServerResponseFactoryInterface;
use kuiper\rpc\server\RpcServerRpcRequestHandler;
use kuiper\rpc\server\ServiceRegistryInterface;
use kuiper\runtime\MappedRequestHandler;
use kuiper\runtime\MiddlewareRequestHandler;
use kuiper\serializer\NormalizerInterface;
use kuiper\web\HttpMessageFactoryConfiguration;
use kuiper\web\middleware\AccessLog as WebAccessLog;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

#[Configuration(dependsOn: [HttpMessageFactoryConfiguration::class])]
class RpcServerConfiguration implements DefinitionConfiguration, ConfigAwareInterface
{
    use ConfigAwareTrait;

    public function getDefinitions(): array
    {
        $this->registerOtelMiddleware();

        $this->config->mergeWhenAbsent([
            'application' => [
                'rpc' => [
                    // RPC 语义层访问日志（业务成败可见性）：默认启用，可关。
                    // 与传输层 web access.log 的分工（字段、通道、采样建议）见
                    // docs/modules/rpc/server.md 的「RPC 访问日志」章节
                    'access_log_enabled' => env_bool('RPC_ACCESS_LOG_ENABLED', true),
                    'access_log_file' => env('RPC_ACCESS_LOG_FILE', '{application.logging.path}/rpc-access.log'),
                    'log_sample_rate' => (float) env('RPC_LOG_SAMPLE_RATE', '1.0'),
                    'server' => [
                        'path' => env('RPC_SERVER_PATH', '/rpc'),
                        // 默认用 v0.8 服务协议的 TARS 报文（kuiper v0.8 的 JSON-RPC 服务端就是这个格式），
                        // 旧部署不新增任何环境变量即可保持兼容；需要严格 JSON-RPC 2.0 时设 RPC_SERVER_CODEC=default
                        'codec' => env('RPC_SERVER_CODEC', 'tars'),
                        // error.data 编码：json（默认，v0.9 的 base64(json{...})）或
                        // php-serialize（恢复 v0.8 的 base64(php-serialize)，让 v0.8 客户端能重建原异常）
                        'error_data_encoding' => env('RPC_SERVER_ERROR_DATA_ENCODING', 'json'),
                        // 错误响应 HTTP 状态码：200（默认，v0.9 行为）或 v08（恢复 v0.8 的
                        // 业务异常 500 / 请求非法 400，供依赖 5xx 告警的部署使用）
                        'error_http_status' => env('RPC_SERVER_ERROR_HTTP_STATUS', '200'),
                        'services' => [],
                    ],
                ],
                // 专用日志通道：RPC 访问日志单独成文件，运维可单独采集与关停
                // （与 web 的 AccessLogLogger 同构——web 记传输层，rpc 记业务成败）
                'logging' => [
                    'loggers' => [
                        'RpcAccessLogLogger' => LoggerConfiguration::createAccessLogger('{application.rpc.access_log_file}'),
                    ],
                    'logger' => [
                        AccessLog::class => 'RpcAccessLogLogger',
                    ],
                ],
            ],
        ]);

        return [
            ServiceRegistryInterface::class => factory([$this, 'createServiceRegistry']),
            RpcServerResponseFactoryInterface::class => autowire(DefaultRpcServerResponseFactory::class),
            CodecRegistry::class => factory([$this, 'createCodecRegistry']),
            RpcServer::class => factory([$this, 'createRpcServer']),
            JsonRpcHttpRequestHandler::class => factory([$this, 'createHttpRequestHandler']),
            JsonRpcHttpApplication::class => factory([$this, 'createHttpApplication']),
            MappedRequestHandler::class => factory([$this, 'createMappedRequestHandler']),
        ];
    }

    /**
     * 创建服务注册表，注册所有标注 #[RpcService] 的组件和配置声明的服务。
     *
     * - 实现类上的 #[RpcService]：实例化并注册该实现
     * - 接口/抽象类上的 #[RpcService]（元数据组件）：从容器解析其实现后注册，
     *   服务名以接口注解为准，实现类无需重复标注
     */
    public function createServiceRegistry(ContainerInterface $container): ServiceRegistryInterface
    {
        $registry = new InMemoryServiceRegistry();
        /** @var array<string, true> 已注册的 ns|service|version，避免接口和实现重复标注时重复实例化 */
        $registered = [];

        // IS_INSTANCEOF 以便同时收集 RpcService 及其子类
        foreach (ComponentCollection::getComponents(RpcService::class, \ReflectionAttribute::IS_INSTANCEOF) as $component) {
            /** @var RpcService $attribute */
            $attribute = $component->getComponentAttribute();
            $componentClass = $component->getComponentClass();
            $className = $componentClass->getName();

            if ($componentClass->isInstantiable()) {
                $implementation = $container->get($className);
            } else {
                // 接口/抽象类上的注解只承载元数据；实现由容器绑定决定
                // （实现类上的 #[Service] 会把实现别名到接口）
                if (!$container->has($className)) {
                    continue;
                }
                $implementation = $container->get($className);
            }
            if (!\is_object($implementation)) {
                continue;
            }

            $serviceName = '' !== $attribute->getService() ? $attribute->getService() : $className;
            $version = '' !== $attribute->getVersion() ? $attribute->getVersion() : '1.0';
            $registeredKey = $attribute->getNs().'|'.$serviceName.'|'.$version;
            if (isset($registered[$registeredKey])) {
                continue;
            }
            $registered[$registeredKey] = true;
            $registry->registerService(
                new ServiceLocatorImpl($serviceName, $attribute->getNs(), $version),
                $implementation
            );
        }

        /** @var array<int|string, mixed> $services */
        $services = $this->config->get('application.rpc.server.services', []);
        foreach ($services as $key => $service) {
            if (is_string($service)) {
                $service = ['class' => $service];
            }
            if (!is_array($service) || !isset($service['class'])) {
                continue;
            }
            $implementation = $service['implementation'] ?? $service['class'];
            if (!is_string($implementation)) {
                continue;
            }
            $serviceName = self::configString($service['service'] ?? (is_string($key) ? $key : $service['class']));
            $version = self::configString($service['version'] ?? '1.0', '1.0');
            $instance = $container->get($implementation);
            if (!is_object($instance)) {
                continue;
            }
            $registry->registerService(
                new ServiceLocatorImpl($serviceName, self::configString($service['ns'] ?? ''), $version),
                $instance
            );
        }

        return $registry;
    }

    public function createCodecRegistry(?LoggerInterface $logger = null): CodecRegistry
    {
        $codec = self::configString($this->config->get('application.rpc.server.codec', 'tars'), 'tars');
        // default 表示严格 JSON-RPC 2.0，tars 表示 v0.8 服务协议的 TARS 报文
        $httpCodec = 'tars' === $codec
            ? new TarsHttpJsonRpcCodec(
                self::createErrorDataEncoder($this->config->get('application.rpc.server.error_data_encoding', 'json')),
                $this->errorStatusCode()
            )
            : new HttpJsonRpcCodec();
        // 严格 JSON-RPC codec 需要探测 v0.8 客户端特征并告警（codec 误配是静默失败，
        // 见互操作验证报告 §7）；TARS codec 覆写了探测开关，@extended 属于正常协议，
        // 注入 logger 不会产生误报
        $httpCodec->setLogger($logger ?? new NullLogger());

        return new CodecRegistry([
            $httpCodec,
            new TcpJsonRpcCodec(),
        ]);
    }

    /**
     * error.data 编码策略：默认 json（v0.9 行为），php-serialize 恢复 v0.8 格式.
     *
     * 未知取值按默认处理（保持向后兼容，不因配置写错导致服务端启动失败）。
     */
    private static function createErrorDataEncoder(mixed $encoding): ErrorDataEncoderInterface
    {
        return 'php-serialize' === self::configString($encoding)
            ? new PhpSerializeErrorDataEncoder()
            : new JsonErrorDataEncoder();
    }

    /**
     * 错误响应的 HTTP 状态码：200（默认，v0.9 行为）或 500（v0.8 业务异常语义）.
     *
     * 仅作用于 TARS codec 的 error 响应；请求非法（400）由
     * {@see JsonRpcHttpRequestHandler} 按同一配置处理。
     */
    private function errorStatusCode(): int
    {
        return 'v08' === self::configString($this->config->get('application.rpc.server.error_http_status', '200'))
            ? TarsHttpJsonRpcCodec::ERROR_STATUS_SERVER_ERROR
            : TarsHttpJsonRpcCodec::ERROR_STATUS_OK;
    }

    public function createRpcServer(
        ContainerInterface $container,
        CodecRegistry $codecRegistry,
        ServiceRegistryInterface $serviceRegistry,
        RpcServerResponseFactoryInterface $responseFactory,
        ?LoggerInterface $logger = null,
        ?NormalizerInterface $normalizer = null,
        ?ReflectionDocBlockFactoryInterface $docBlockFactory = null,
    ): RpcServer {
        $handler = new RpcServerRpcRequestHandler(
            $serviceRegistry,
            $responseFactory,
            null,
            null !== $normalizer ? new RpcArgumentResolver($normalizer, $docBlockFactory) : null
        );
        if (null !== $logger) {
            $handler->setLogger($logger);
        }
        // 客户端配置键是复数 middlewares，服务端历史上是单数 middleware；
        // 统一为复数并迁移期兼容读取单数键（单数键计划下个大版本移除）
        $middlewares = $this->config->get('application.rpc.server.middlewares');
        if (null === $middlewares) {
            $middlewares = $this->config->get('application.rpc.server.middleware', []);
        }
        $resolvedMiddlewares = $this->resolveMiddlewares((array) $middlewares, $container);

        // RPC 语义层访问日志默认启用：挂在链首（最外层），保证每一次进入 RPC
        // 处理链的调用都留痕——外层只有框架自己，用户中间件（限流、鉴权等）
        // 抛出的异常也会先经过这里。挂在链内会让外层中间件抛出的异常绕过日志。
        // 用户已在配置里显式挂载 AccessLog 时不重复挂载。
        if ($this->config->getBool('application.rpc.access_log_enabled', true)
            && !$this->containsMiddleware($resolvedMiddlewares, AccessLog::class)) {
            $accessLog = $container->get(AccessLog::class);
            if (!$accessLog instanceof MiddlewareInterface) {
                throw new \InvalidArgumentException(\sprintf('服务 %s 不是合法的 RPC 中间件', AccessLog::class));
            }
            array_unshift($resolvedMiddlewares, $accessLog);
        }
        foreach ($resolvedMiddlewares as $resolved) {
            $handler->addMiddleware($resolved);
        }

        return new RpcServer($codecRegistry, $handler);
    }

    /**
     * 把配置里的中间件解析为实例：类名字符串从容器取，非中间件值静默跳过.
     *
     * @param array<mixed> $middlewares
     *
     * @return array<MiddlewareInterface>
     */
    private function resolveMiddlewares(array $middlewares, ContainerInterface $container): array
    {
        $resolvedMiddlewares = [];
        foreach ($middlewares as $middleware) {
            $resolved = $middleware instanceof MiddlewareInterface
                ? $middleware
                : (is_string($middleware) ? $container->get($middleware) : null);
            if ($resolved instanceof MiddlewareInterface) {
                $resolvedMiddlewares[] = $resolved;
            }
        }

        return $resolvedMiddlewares;
    }

    /**
     * 检查已解析的中间件链里是否已有指定类的实例（避免默认挂载与用户配置重复）.
     *
     * @param array<mixed> $middlewares
     */
    private function containsMiddleware(array $middlewares, string $middlewareClass): bool
    {
        foreach ($middlewares as $middleware) {
            if ($middleware instanceof $middlewareClass) {
                return true;
            }
        }

        return false;
    }

    /**
     * 统一的 HTTP 入口：存在 web handler 时按路径/端口分发，否则所有请求交给 JSON-RPC.
     */
    public function createMappedRequestHandler(
        ContainerInterface $container,
        JsonRpcHttpApplication $rpcHandler,
    ): MappedRequestHandler {
        $rpcPath = self::configString($this->config->get(
            'application.http.rpc_path',
            $this->config->get('application.rpc.server.path', '/rpc')
        ));
        $rpcPort = $this->config->get('application.http.rpc_port')
            ?? $this->config->get('application.rpc.server.port');

        $webHandler = $container->has(RequestHandlerInterface::class)
            ? $container->get(RequestHandlerInterface::class)
            : null;

        $routes = [];
        if (null !== $webHandler) {
            if ('' !== $rpcPath) {
                $routes[] = [MappedRequestHandler::byPathPrefix($rpcPath), $rpcHandler];
            }
            if (is_numeric($rpcPort)) {
                $routes[] = [MappedRequestHandler::byPort((int) $rpcPort), $rpcHandler];
            }
        }

        $fallback = $webHandler instanceof RequestHandlerInterface ? $webHandler : $rpcHandler;

        return new MappedRequestHandler($fallback, $routes);
    }

    public function createHttpRequestHandler(
        RpcServer $rpcServer,
        ResponseFactoryInterface $responseFactory,
        ?LoggerInterface $logger = null,
    ): JsonRpcHttpRequestHandler {
        return new JsonRpcHttpRequestHandler(
            $rpcServer,
            $responseFactory,
            $logger,
            'v08' === self::configString($this->config->get('application.rpc.server.error_http_status', '200'))
        );
    }

    public function createHttpApplication(
        ContainerInterface $container,
        JsonRpcHttpRequestHandler $requestHandler,
        ResponseFactoryInterface $responseFactory,
    ): JsonRpcHttpApplication {
        $rpcPaths = $this->config->get('application.rpc.server.paths');
        $paths = null;
        if (is_array($rpcPaths)) {
            $paths = array_values(array_filter($rpcPaths, 'is_string'));
        }

        return new JsonRpcHttpApplication(
            $this->wrapWithAccessLog($container, $requestHandler),
            $responseFactory,
            $paths
        );
    }

    /**
     * 把 JSON-RPC HTTP 请求接入 web 访问日志.
     *
     * POST /rpc 本质是 HTTP 请求，但经 MappedRequestHandler 按 rpc_path 前缀
     * 分发后不经过 Slim 中间件栈，挂载在 web 链上的 AccessLog 看不到它们——
     * 运维在 access.log 里看不到 RPC 流量（0.9.4-RC4 下游冒烟反馈）。
     *
     * application.web.access_log_include_rpc 开启时（默认 true），复用 web 的
     * AccessLog bean（同 logger、同 CLF 格式、同采样率）包装 JSON-RPC 请求
     * 处理器，与 web 请求写入同一个 access.log，`POST .../rpc` 的路径天然区分。
     *
     * - 包装在内层 JsonRpcHttpRequestHandler 上：JsonRpcHttpApplication 的
     *   健康检查路径（/health、/status.html）不经过包装层，不产生探针噪音，
     *   与 web 侧 HealthyStatus 短路后再过 AccessLog 的行为一致；
     * - JSON-RPC 业务错误在 HTTP 层仍是 200（协议标准），access.log 不表达
     *   RPC 成败；成败语义由 RPC 语义层访问日志（server\middleware\AccessLog，
     *   默认启用，写独立的 rpc-access.log）提供，两层分工见
     *   docs/modules/rpc/server.md 的「RPC 访问日志」章节；
     * - web 组件未装配（容器无 AccessLog bean）时静默跳过，不影响纯 RPC 部署。
     */
    private function wrapWithAccessLog(ContainerInterface $container, RequestHandlerInterface $handler): RequestHandlerInterface
    {
        if (!$this->config->getBool('application.web.access_log_enabled', true)
            || !$this->config->getBool('application.web.access_log_include_rpc', true)) {
            return $handler;
        }
        if (!$container->has(WebAccessLog::class)) {
            return $handler;
        }
        $accessLog = $container->get(WebAccessLog::class);
        if (!$accessLog instanceof WebAccessLog) {
            return $handler;
        }

        return new MiddlewareRequestHandler($accessLog, $handler);
    }

    /**
     * RPC 语义层访问日志中间件.
     *
     * 记录每次 RPC 调用的业务成败（成功 / 业务失败 / 异常），与传输层的
     * web access.log 分工：web 记「请求到达 + HTTP 状态」，这里记
     * 「这次调用业务上成没成」，失败时附带失败原因类型（error_type）。
     *
     * 日志走专用通道 RpcAccessLogLogger（默认 {application.logging.path}/rpc-access.log），
     * 运维可单独采集与关停；采样率由 application.rpc.log_sample_rate 控制，
     * 失败请求不参与采样（保证告警信号不被采样丢弃）。
     */
    #[Bean]
    public function rpcServerAccessLog(
        LoggerFactoryInterface $loggerFactory,
        #[Inject('application.rpc.log_sample_rate')]
        float $sampleRate,
    ): AccessLog {
        if ($sampleRate < 0.0 || $sampleRate > 1.0) {
            throw new \InvalidArgumentException(\sprintf('配置项 application.rpc.log_sample_rate 必须在 0.0 到 1.0 之间，当前值: %f', $sampleRate));
        }

        $accessLog = new AccessLog(null, $sampleRate);
        $accessLog->setLogger($loggerFactory->create(AccessLog::class));

        return $accessLog;
    }

    /**
     * 将 mixed 类型配置值转换为字符串.
     */
    private static function configString(mixed $value, string $default = ''): string
    {
        return is_scalar($value) ? (string) $value : $default;
    }

    /**
     * OpenTelemetry 的服务端埋点中间件（可选集成）.
     *
     * 埋点类与 rpc 包同属被观测方：未安装 kuiper/otel 时整个 Bean 与中间件都不注册，
     * 因此 rpc 包不需要硬依赖 otel（只在 suggest 中声明）。
     */
    #[Bean]
    #[ConditionalOnClass(Telemetry::class)]
    public function traceRpcServer(Telemetry $telemetry, TelemetryMetrics $metrics): TraceRpcServer
    {
        return new TraceRpcServer($telemetry, $metrics);
    }

    /**
     * 开启 RPC 埋点时把中间件挂到服务端中间件链（插到最前面）.
     */
    private function registerOtelMiddleware(): void
    {
        // 客户端/服务端注册逻辑共用 RpcTraceSupport（历史上复制了两份）
        // 与客户端键名统一为复数 middlewares（读取端兼容旧的单数 middleware）：
        // 写入复数键前先把旧单数键内容迁移过来，避免旧配置被静默挤出
        RpcTraceSupport::registerOtelMiddleware($this->config, 'server', 'middlewares', TraceRpcServer::class, true, 'middleware');
    }
}
