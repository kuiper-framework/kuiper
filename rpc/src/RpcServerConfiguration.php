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

use kuiper\otel\Telemetry;
use kuiper\otel\TelemetryMetrics;
use kuiper\reflection\ReflectionDocBlockFactoryInterface;
use kuiper\rpc\attribute\RpcService;
use kuiper\rpc\codec\CodecRegistry;
use kuiper\rpc\codec\HttpJsonRpcCodec;
use kuiper\rpc\codec\TarsHttpJsonRpcCodec;
use kuiper\rpc\codec\TcpJsonRpcCodec;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\otel\TraceRpcServer;
use kuiper\rpc\server\DefaultRpcServerResponseFactory;
use kuiper\rpc\server\InMemoryServiceRegistry;
use kuiper\rpc\server\JsonRpcHttpApplication;
use kuiper\rpc\server\JsonRpcHttpRequestHandler;
use kuiper\rpc\server\RpcArgumentResolver;
use kuiper\rpc\server\RpcServer;
use kuiper\rpc\server\RpcServerResponseFactoryInterface;
use kuiper\rpc\server\RpcServerRpcRequestHandler;
use kuiper\rpc\server\ServiceRegistryInterface;
use kuiper\runtime\MappedRequestHandler;
use kuiper\serializer\NormalizerInterface;
use kuiper\web\HttpMessageFactoryConfiguration;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;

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
                    'server' => [
                        'path' => env('RPC_SERVER_PATH', '/rpc'),
                        // 默认用 v0.8 服务协议的 TARS 报文（kuiper v0.8 的 JSON-RPC 服务端就是这个格式），
                        // 旧部署不新增任何环境变量即可保持兼容；需要严格 JSON-RPC 2.0 时设 RPC_SERVER_CODEC=default
                        'codec' => env('RPC_SERVER_CODEC', 'tars'),
                        'services' => [],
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

    public function createCodecRegistry(): CodecRegistry
    {
        $codec = self::configString($this->config->get('application.rpc.server.codec', 'tars'), 'tars');
        // default 表示严格 JSON-RPC 2.0，tars 表示 v0.8 服务协议的 TARS 报文
        $httpCodec = 'tars' === $codec
            ? new TarsHttpJsonRpcCodec()
            : new HttpJsonRpcCodec();

        return new CodecRegistry([
            $httpCodec,
            new TcpJsonRpcCodec(),
        ]);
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
        foreach ((array) $this->config->get('application.rpc.server.middleware', []) as $middleware) {
            $resolved = $middleware instanceof middleware\MiddlewareInterface
                ? $middleware
                : (is_string($middleware) ? $container->get($middleware) : null);
            if ($resolved instanceof middleware\MiddlewareInterface) {
                $handler->addMiddleware($resolved);
            }
        }

        return new RpcServer($codecRegistry, $handler);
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
        return new JsonRpcHttpRequestHandler($rpcServer, $responseFactory, $logger);
    }

    public function createHttpApplication(
        JsonRpcHttpRequestHandler $requestHandler,
        ResponseFactoryInterface $responseFactory,
    ): JsonRpcHttpApplication {
        $rpcPaths = $this->config->get('application.rpc.server.paths');
        $paths = null;
        if (is_array($rpcPaths)) {
            $paths = array_values(array_filter($rpcPaths, 'is_string'));
        }

        return new JsonRpcHttpApplication(
            $requestHandler,
            $responseFactory,
            $paths
        );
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
        if (!class_exists(Telemetry::class)) {
            return;
        }
        if ('true' !== env('OTEL_ENABLED', 'false') || 'true' !== env('OTEL_INSTRUMENTATION_RPC_ENABLED', 'true')) {
            return;
        }
        /** @var array<mixed> $rpcConfig */
        $rpcConfig = $this->config->get('application.rpc', []);
        $rpcConfig = is_array($rpcConfig) ? $rpcConfig : [];
        $server = $rpcConfig['server'] ?? [];
        $server = is_array($server) ? $server : [];
        /** @var array<mixed> $middlewares */
        $middlewares = $server['middleware'] ?? [];
        $middlewares = is_array($middlewares) ? $middlewares : [];
        if (!in_array(TraceRpcServer::class, $middlewares, true)) {
            array_unshift($middlewares, TraceRpcServer::class);
            $server['middleware'] = $middlewares;
            $rpcConfig['server'] = $server;
            $this->config->set('application.rpc', $rpcConfig);
        }
    }
}
