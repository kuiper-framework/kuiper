<?php

declare(strict_types=1);

namespace kuiper\rpc;

use function DI\factory;

use GuzzleHttp\Client;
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
use kuiper\rpc\attribute\RpcClient;
use kuiper\rpc\client\DefaultRpcRequestHandler;
use kuiper\rpc\client\middleware\NamespaceAsHost;
use kuiper\rpc\client\middleware\ServiceDiscovery;
use kuiper\rpc\client\ProxyGenerator;
use kuiper\rpc\client\RpcExecutorFactory;
use kuiper\rpc\client\RpcRequestFactory;
use kuiper\rpc\codec\CodecRegistry;
use kuiper\rpc\codec\HttpJsonRpcCodec;
use kuiper\rpc\codec\RequestCodecInterface;
use kuiper\rpc\codec\ResponseCodecInterface;
use kuiper\rpc\codec\TarsHttpJsonRpcCodec;
use kuiper\rpc\middleware\MiddlewareInterface;
use kuiper\rpc\otel\RpcTraceSupport;
use kuiper\rpc\otel\TraceRpcClient;
use kuiper\rpc\servicediscovery\DnsServiceResolver;
use kuiper\rpc\servicediscovery\StaticServiceResolver;
use kuiper\rpc\transporter\Endpoint;
use kuiper\rpc\transporter\GuzzleHttpTransporter;
use kuiper\serializer\SerializerInterface;
use Psr\Container\ContainerInterface;
use Psr\SimpleCache\CacheInterface;

#[Configuration(dependsOn: [
    \kuiper\serializer\SerializerConfiguration::class,
    \kuiper\reflection\ReflectionConfiguration::class,
])]
#[ConditionalOnClass(Client::class)]
class RpcClientConfiguration implements DefinitionConfiguration, ConfigAwareInterface
{
    use ConfigAwareTrait;

    public function getDefinitions(): array
    {
        $this->registerOtelMiddleware();
        $this->config->mergeWhenAbsent([
            'application' => [
                'rpc' => [
                    'default' => [
                        'protocol' => 'http',
                        // 默认用 v0.8 服务协议的 TARS 报文，与 RPC 服务端的默认保持一致；
                        // 需要严格 JSON-RPC 2.0 时设 application.rpc.default.serialization = jsonrpc
                        'serialization' => 'tars',
                        // host 缺省（null）= 零配置寻址：以客户端自己的服务命名空间（ns）
                        // 作为主机名（v0.8 的 NamespaceAsHost 语义）。ns 同时是 k8s
                        // headless Service 的名字，由集群 DNS 解析到服务 pod，因此下游
                        // 无需配置服务地址；需要固定地址时用 default.host 或
                        // RPC_{NS}_{SERVICE}__HOST 显式覆盖
                        'host' => null,
                        // 与 v0.8 时代部署一致（JSONRPC_DEFAULT_PORT=8000）
                        'port' => 8000,
                        'path' => '/rpc',
                        // 服务发现：默认关闭；type=static 用静态地址表，type=dns 走 DNS 解析。
                        // 必须放在 default 下：createServiceDiscoveryMiddleware 读取的是
                        // 合并后的 default 配置，写在 application.rpc 顶层会导致
                        // 默认块与 RPC_SERVICE_DISCOVERY_* 环境变量永远不生效
                        'service_discovery' => [
                            'enabled' => 'true' === env('RPC_SERVICE_DISCOVERY_ENABLED', 'false'),
                            'type' => env('RPC_SERVICE_DISCOVERY_TYPE', 'static'),
                            'load_balance' => env('RPC_SERVICE_DISCOVERY_LOAD_BALANCE', 'round_robin'),
                            // 静态地址表：键为 ServiceLocator（namespace:name:version）或服务名，值为地址列表
                            'services' => [],
                        ],
                    ],
                    'services' => [],
                ],
            ],
        ]);

        return $this->createRpcClientProxies();
    }

    /**
     * @return array<mixed>
     */
    private function createRpcClientProxies(): array
    {
        $self = $this;
        $definitions = [];
        // IS_INSTANCEOF：连同 RpcClient 的子类一起收集（如 v0.8 风格的
        // #[JsonRpcClient]，由项目自定义的兼容 attribute 继承而来），
        // 这样 v0.8 项目可以保留原样的客户端接口而无需用 tars-gen 0.9 重新生成
        foreach (ComponentCollection::getComponents(RpcClient::class, \ReflectionAttribute::IS_INSTANCEOF) as $component) {
            $interfaceName = $component->getComponentClass()->getName();
            $rpcClientAttribute = $component->getComponentAttribute();
            $definitions[$interfaceName] = factory(
                function (ContainerInterface $container) use ($self, $interfaceName, $rpcClientAttribute) {
                    if (!$rpcClientAttribute instanceof RpcClient) {
                        throw new \InvalidArgumentException(sprintf('Invalid RpcClient attribute for %s', $interfaceName));
                    }
                    $executorFactory = $self->createExecutorFactory($container, $rpcClientAttribute, $interfaceName);
                    $proxyGenerator = new ProxyGenerator();
                    /** @var class-string $interfaceName */
                    $generated = $proxyGenerator->generate($interfaceName);
                    $generated->eval();

                    return new ($generated->getClassName())($executorFactory);
                }
            );
        }

        return $definitions;
    }

    private function createExecutorFactory(
        ContainerInterface $container,
        RpcClient $rpcClient,
        string $interfaceName = '',
    ): RpcExecutorFactory {
        /** @var array<string, mixed> $rpcConfig */
        $rpcConfig = $this->config->get('application.rpc', []);
        $defaultConfig = $rpcConfig['default'] ?? [];

        // 从 services 数组中匹配配置
        $services = $rpcConfig['services'] ?? [];
        $normalizedServices = [];
        if (is_array($services)) {
            foreach ($services as $serviceConfig) {
                if (!is_array($serviceConfig)) {
                    continue;
                }
                $entry = [];
                foreach ($serviceConfig as $key => $value) {
                    if (is_string($key)) {
                        $entry[$key] = $value;
                    }
                }
                $normalizedServices[] = $entry;
            }
        }
        $serviceConfig = $this->matchServiceConfig($normalizedServices, $rpcClient);

        // Env 覆盖（Env > serviceConfig > default）
        $envOptions = $this->envOptions($rpcClient, $interfaceName);
        // attribute 上的 endpoint（v0.8 的写法）作为服务地址的默认值：
        // 优先级低于环境变量，高于 application.rpc 的配置
        $attributeOptions = $this->attributeOptions($rpcClient);
        $config = array_merge(
            is_array($defaultConfig) ? $defaultConfig : [],
            $serviceConfig,
            $attributeOptions,
            $envOptions
        );

        $endpoint = $this->createEndpoint($config, $rpcClient->getNs());

        // 创建 transporter
        $httpClient = new Client($this->createHttpClientOptions($config, $endpoint));
        $transporter = new GuzzleHttpTransporter($httpClient);

        // 创建 handler：按报文格式选择 codec（TARS 或严格 JSON-RPC 2.0）
        $codecRegistry = new CodecRegistry([$this->createCodec($this->resolveSerialization($rpcClient, $config))]);
        $handler = new DefaultRpcRequestHandler($transporter, $codecRegistry);

        // 获取依赖
        $serializer = $container->get(SerializerInterface::class);
        if (!$serializer instanceof SerializerInterface) {
            throw new \RuntimeException('SerializerInterface is not available');
        }
        $reflectionFactory = $container->get(ReflectionDocBlockFactoryInterface::class);
        if (!$reflectionFactory instanceof ReflectionDocBlockFactoryInterface) {
            // 配置类 dependsOn ReflectionConfiguration，正常装配一定提供该服务；
            // 类型不符时抛异常而不是静默置 null 丢掉 docblock 类型信息
            throw new \RuntimeException('ReflectionDocBlockFactoryInterface is not available');
        }

        // 每个 RPC 请求都带上配置的 endpoint，HTTP codec 据此生成请求 URL（host、port、path 都生效）
        return new RpcExecutorFactory(
            $handler,
            $this->resolveMiddlewares($container, $config),
            new RpcRequestFactory($serializer, $endpoint),
            $serializer,
            $reflectionFactory,
        );
    }

    /**
     * 构造 Guzzle 客户端选项.
     *
     * `timeout` / `connect_timeout` 单位为秒（与 Guzzle 语义一致），可配在
     * `application.rpc.default`、`application.rpc.services[]` 里，或用环境变量
     * `RPC_{NS}_{SERVICE}__TIMEOUT` / `__CONNECT_TIMEOUT` 覆盖。
     *
     * 未配置时不设置这两个选项，即沿用 Guzzle 默认的"不超时"——调用方可能被
     * 下游无响应一直挂住（重试中间件还会把挂起时间成倍放大），生产环境务必显式配置。
     *
     * @param array<mixed> $config
     *
     * @return array<string, mixed>
     */
    private function createHttpClientOptions(array $config, Endpoint $endpoint): array
    {
        $options = [
            'base_uri' => (string) $endpoint,
            // http_errors 关闭：RPC 的错误在响应体里（v0.8 服务端用 4xx/5xx + error 结构返回），
            // 不能让 Guzzle 提前抛 HTTP 异常，否则业务错误码会丢失
            'http_errors' => false,
        ];
        foreach (['timeout', 'connect_timeout'] as $key) {
            $value = $config[$key] ?? null;
            if (is_numeric($value)) {
                $options[$key] = (float) $value;
            }
        }

        return $options;
    }

    /**
     * 解析配置里的客户端中间件（default 与 services 都支持 `middlewares` 键，
     * 字符串按容器 Bean 解析，用于挂 OTel 等 RPC 埋点）.
     *
     * 服务发现开启时，`ServiceDiscovery` 中间件会被自动放在链首
     * （它必须早于 codec 编码执行，才能用解析出的地址替换请求地址）.
     *
     * @param array<mixed> $config
     *
     * @return array<int, MiddlewareInterface>
     */
    private function resolveMiddlewares(ContainerInterface $container, array $config): array
    {
        $middlewares = [];
        $serviceDiscovery = $this->createServiceDiscoveryMiddleware($container, $config);
        if (null !== $serviceDiscovery) {
            $middlewares[] = $serviceDiscovery;
        }
        // 零配置寻址的运行时兜底：endpoint 的 host 为空时用服务命名空间补齐。
        // 框架自建客户端的 host 已在 createEndpoint() 里解析好（ns 兜底），
        // 中间件这里是 no-op；挂上它保证手工装配 RpcExecutorFactory、或自定义
        // 中间件替换 endpoint 的场景仍然零配置可用
        $middlewares[] = new NamespaceAsHost();
        $configured = $config['middlewares'] ?? [];
        $configured = is_array($configured) ? $configured : [];
        foreach ($configured as $middleware) {
            $resolved = is_string($middleware) ? $container->get($middleware) : $middleware;
            if ($resolved instanceof MiddlewareInterface) {
                $middlewares[] = $resolved;
            }
        }

        return $middlewares;
    }

    /**
     * 按配置创建服务发现中间件（未开启时返回 null）.
     *
     * resolver 类型（`service_discovery.type`）：
     *  - `static`（默认）：静态地址表 `services`；
     *  - `dns`：DNS 解析，主机名模板见 DnsServiceResolver。
     *
     * @param array<mixed> $config
     */
    private function createServiceDiscoveryMiddleware(ContainerInterface $container, array $config): ?MiddlewareInterface
    {
        $settings = $config['service_discovery'] ?? [];
        if (!is_array($settings) || true !== ($settings['enabled'] ?? false)) {
            return null;
        }

        $type = $settings['type'] ?? 'static';
        $resolver = 'dns' === $type
            ? $this->createDnsServiceResolver($settings)
            : $this->createStaticServiceResolver($settings);

        $cache = $container->get(CacheInterface::class);
        if (!$cache instanceof CacheInterface) {
            throw new \RuntimeException('CacheInterface is not available, service discovery requires a PSR-16 cache');
        }

        $loadBalance = $settings['load_balance'] ?? 'round_robin';
        $cacheTtl = $settings['cache_ttl'] ?? 60;

        return new ServiceDiscovery(
            $resolver,
            $cache,
            is_string($loadBalance) && '' !== $loadBalance ? $loadBalance : 'round_robin',
            is_numeric($cacheTtl) ? max(1, (int) $cacheTtl) : 60,
        );
    }

    /**
     * @param array<mixed> $settings
     */
    private function createDnsServiceResolver(array $settings): DnsServiceResolver
    {
        $template = $settings['hostname_template'] ?? DnsServiceResolver::DEFAULT_HOSTNAME_TEMPLATE;
        // 默认 http：客户端 CodecRegistry 只有 HTTP codec，生成 tcp endpoint
        // 会在 DefaultRpcRequestHandler 的 codec 查找时抛 "No request codec found"
        $protocol = $settings['protocol'] ?? 'http';
        $queryPrefix = $settings['query_prefix'] ?? '';

        return DnsServiceResolver::create(
            is_string($template) ? $template : DnsServiceResolver::DEFAULT_HOSTNAME_TEMPLATE,
            // 默认 http：客户端 CodecRegistry 只有 HTTP codec，生成 tcp endpoint
            // 会在 DefaultRpcRequestHandler 的 codec 查找时抛 "No request codec found"
            is_string($protocol) ? $protocol : 'http',
            is_string($queryPrefix) ? $queryPrefix : '',
        );
    }

    /**
     * @param array<mixed> $settings
     */
    private function createStaticServiceResolver(array $settings): StaticServiceResolver
    {
        $services = $settings['services'] ?? [];
        $serviceMap = [];
        foreach (is_array($services) ? $services : [] as $key => $addresses) {
            if (!is_string($key) || !is_array($addresses)) {
                continue;
            }
            $serviceMap[$key] = array_values(array_filter($addresses, static fn ($a): bool => is_string($a)));
        }

        return new StaticServiceResolver($serviceMap);
    }

    /**
     * 用生效的配置（default < services < 环境变量）构造服务 endpoint.
     *
     * @param array<mixed> $config
     */
    private function createEndpoint(array $config, string $namespace = ''): Endpoint
    {
        $protocol = $config['protocol'] ?? 'http';
        if (!is_string($protocol)) {
            throw new \InvalidArgumentException('RPC protocol must be a string, got '.get_debug_type($protocol));
        }
        if ('http' !== $protocol) {
            throw new \InvalidArgumentException("Unsupported RPC protocol: {$protocol}. v1 only supports 'http'.");
        }

        $host = $this->resolveHost($config['host'] ?? null, $namespace);
        $rawPort = $config['port'] ?? 8000;
        $port = is_numeric($rawPort) ? (int) $rawPort : 8000;
        $path = $config['path'] ?? '/rpc';
        if (!is_string($path)) {
            throw new \InvalidArgumentException('RPC path must be a string, got '.get_debug_type($path));
        }

        $tls = $config['tls'] ?? false;
        if (is_string($tls)) {
            // 环境变量覆盖时是字符串，"false" 不能被当成真值
            $tls = filter_var($tls, FILTER_VALIDATE_BOOLEAN);
        }
        $scheme = ($tls || 443 === $port) ? 'https' : 'http';

        return new Endpoint($scheme, $host, $port, path: '/'.ltrim($path, '/'));
    }

    /**
     * 解析 RPC 客户端的主机名：显式配置优先，未配置时以服务命名空间（ns）兜底.
     *
     * 零配置寻址（与 v0.8 的 NamespaceAsHost 语义一致）：ns 既是协议命名空间，
     * 也是 k8s headless Service 的名字，未配置 host 时用它作主机名，由集群 DNS
     * 解析到服务 pod IP。ns 为空（接口没写 ns）时没有可用的主机名，回退 localhost。
     */
    private function resolveHost(mixed $host, string $namespace): string
    {
        if (!is_string($host)) {
            // 与原 (string) 强转语义一致：标量正常转换，非法配置视为未配置
            $host = is_scalar($host) ? (string) $host : '';
        }
        $host = trim($host);
        if ('' !== $host) {
            return $host;
        }

        return '' !== $namespace ? $namespace : 'localhost';
    }

    /**
     * 选择 HTTP 报文格式的 codec.
     *
     * 序列化类型决定 codec：TARS 报文用 {@see TarsHttpJsonRpcCodec}，其余按 JSON-RPC 2.0。
     */
    private function createCodec(string $serialization): RequestCodecInterface&ResponseCodecInterface
    {
        return TarsHttpJsonRpcCodec::isTarsSerialization($serialization)
            ? new TarsHttpJsonRpcCodec()
            : new HttpJsonRpcCodec();
    }

    /**
     * 生效的报文格式：接口上的 `#[RpcClient(serialization: ...)]` 优先，
     * 其次是配置里的 serialization（application.rpc 的 default / services / RPC_*__SERIALIZATION）.
     *
     * @param array<mixed> $config
     */
    private function resolveSerialization(RpcClient $rpcClient, array $config): string
    {
        if (TarsHttpJsonRpcCodec::isTarsSerialization($rpcClient->getSerialization())) {
            return $rpcClient->getSerialization();
        }

        $configured = $config['serialization'] ?? null;

        return is_string($configured) && TarsHttpJsonRpcCodec::isTarsSerialization($configured)
            ? $configured
            : $rpcClient->getSerialization();
    }

    /**
     * 从 services 数组中匹配配置（匹配 ns + service，version 精确匹配优先）.
     *
     * @param array<int, array<string, mixed>> $services
     *
     * @return array<mixed>
     */
    private function matchServiceConfig(array $services, RpcClient $rpcClient): array
    {
        $wildcardMatch = [];
        foreach ($services as $serviceConfig) {
            $ns = $serviceConfig['ns'] ?? '';
            $service = $serviceConfig['service'] ?? '';
            $version = $serviceConfig['version'] ?? '';

            if ($ns !== $rpcClient->getNs() || $service !== $rpcClient->getService()) {
                continue;
            }

            // 精确版本匹配，立即返回
            if ('' !== $version && $version === $rpcClient->getVersion()) {
                return $serviceConfig;
            }

            // 空 version = 通配，记录但继续查找精确匹配
            if ('' === $version) {
                $wildcardMatch = $serviceConfig;
            }
        }

        return $wildcardMatch;
    }

    /**
     * 读取服务地址相关的环境变量.
     *
     * 支持两种前缀（新的优先）：
     *  - RPC_{NS}_{SERVICE}__{KEY}：v0.9 的约定；
     *  - JSONRPC_CLIENT_{接口全类名}__{KEY}：v0.8 的约定（kuiper\jsonrpc 的 JsonRpcClientFactory），
     *    让 v0.8 项目的 .env / 部署环境变量无需改动即可继续使用。
     *
     * @return array<mixed>
     */
    private function envOptions(RpcClient $rpcClient, string $interfaceName = ''): array
    {
        // 格式: RPC_{NS}_{SERVICE}__{KEY}
        $parts = array_filter([$rpcClient->getNs(), $rpcClient->getService()]);
        // `-` 也要替换：tars-generator 生成的 #[RpcClient] 常带形如 "winwin-event-bus" 的服务名，
        // 含连字符的环境变量名无法在 shell / k8s 中设置
        $prefix = 'RPC_'.str_replace(['.', '\\', '-'], '_', strtoupper(implode('_', $parts))).'__';
        $options = [];
        // getenv() 不受 variables_order 影响；$_ENV 在 "GPCS" 配置下是空的
        $variables = array_merge(getenv(), $_ENV);
        foreach ($variables as $key => $value) {
            if (is_string($key) && str_starts_with($key, $prefix)) {
                $name = strtolower(substr($key, strlen($prefix)));
                $options[$name] = $value;
            }
        }

        // v0.8 的前缀：JSONRPC_CLIENT_ + 接口全类名（大写，. \ - 换成 _）
        if ('' !== $interfaceName) {
            $legacyPrefix = 'JSONRPC_CLIENT_'.str_replace(['.', '\\', '-'], '_', strtoupper($interfaceName)).'__';
            foreach ($variables as $key => $value) {
                if (!is_string($key) || !str_starts_with($key, $legacyPrefix)) {
                    continue;
                }
                $name = strtolower(substr($key, strlen($legacyPrefix)));
                if ('endpoint' === $name && is_string($value)) {
                    // v0.8 的 ENDPOINT 是完整 URL，拆成 host / port / path / tls 后再合并
                    foreach ($this->parseEndpoint($value) as $parsedKey => $parsedValue) {
                        if (!array_key_exists($parsedKey, $options)) {
                            $options[$parsedKey] = $parsedValue;
                        }
                    }
                    continue;
                }
                // 新前缀优先，同名键不覆盖
                if (!array_key_exists($name, $options)) {
                    $options[$name] = $value;
                }
            }
        }

        return $options;
    }

    /**
     * attribute 上的地址选项（v0.8 的 #[RpcClient(endpoint: ...)] 写法）.
     *
     * @return array<string, mixed>
     */
    private function attributeOptions(RpcClient $rpcClient): array
    {
        $options = [];
        $endpoint = $rpcClient->getEndpoint();
        if ('' !== $endpoint) {
            $options = $this->parseEndpoint($endpoint);
        }
        $protocol = $rpcClient->getProtocol();
        if ('' !== $protocol && !isset($options['protocol'])) {
            $options['protocol'] = $protocol;
        }

        return $options;
    }

    /**
     * 把 endpoint（完整 URL）解析成 host / port / path / tls.
     *
     * @return array<string, mixed>
     */
    private function parseEndpoint(string $endpoint): array
    {
        $parts = parse_url($endpoint);
        if (false === $parts || !isset($parts['host'])) {
            return [];
        }
        $config = ['host' => $parts['host']];
        if (isset($parts['port'])) {
            $config['port'] = (int) $parts['port'];
        }
        if (isset($parts['path']) && '' !== $parts['path']) {
            $config['path'] = $parts['path'];
        }
        if (isset($parts['scheme']) && 'https' === strtolower($parts['scheme'])) {
            $config['tls'] = true;
        }

        return $config;
    }

    /**
     * OpenTelemetry 的客户端埋点中间件（可选集成）.
     *
     * 埋点类与 rpc 包同属被观测方：未安装 kuiper/otel 时整个 Bean 与中间件都不注册，
     * 因此 rpc 包不需要硬依赖 otel（只在 suggest 中声明）。
     */
    #[Bean]
    #[ConditionalOnClass(Telemetry::class)]
    public function traceRpcClient(Telemetry $telemetry, TelemetryMetrics $metrics): TraceRpcClient
    {
        return new TraceRpcClient($telemetry, $metrics);
    }

    /**
     * 开启 RPC 埋点时把中间件挂到客户端中间件链.
     */
    private function registerOtelMiddleware(): void
    {
        // 客户端/服务端注册逻辑共用 RpcTraceSupport（历史上复制了两份）
        RpcTraceSupport::registerOtelMiddleware($this->config, 'default', 'middlewares', TraceRpcClient::class, false);
    }
}
