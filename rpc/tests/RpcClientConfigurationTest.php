<?php

declare(strict_types=1);

namespace kuiper\rpc\tests;

use kuiper\helper\Config;
use kuiper\rpc\attribute\RpcClient;
use kuiper\rpc\client\middleware\NamespaceAsHost;
use kuiper\rpc\client\middleware\ServiceDiscovery;
use kuiper\rpc\client\RpcExecutorFactory;
use kuiper\rpc\codec\CodecRegistry;
use kuiper\rpc\codec\HttpJsonRpcCodec;
use kuiper\rpc\codec\RequestCodecInterface;
use kuiper\rpc\codec\ResponseCodecInterface;
use kuiper\rpc\codec\TarsHttpJsonRpcCodec;
use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\middleware\MiddlewareInterface;
use kuiper\rpc\RpcClientConfiguration;
use kuiper\rpc\servicediscovery\DnsServiceResolver;
use kuiper\rpc\transporter\Endpoint;
use kuiper\serializer\Serializer;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

class RpcClientConfigurationTest extends TestCase
{
    private RpcClientConfiguration $configuration;
    /** @var string[] */
    private array $envKeys = [];

    /** @var string[] */
    private array $processEnvKeys = [];

    protected function setUp(): void
    {
        $this->configuration = new RpcClientConfiguration();
        $this->configuration->setConfig(Config::create());
    }

    protected function tearDown(): void
    {
        foreach ($this->envKeys as $key) {
            unset($_ENV[$key]);
        }
        foreach ($this->processEnvKeys as $key) {
            putenv($key);
        }
        $this->envKeys = [];
        $this->processEnvKeys = [];
    }

    // --- matchServiceConfig 测试 ---

    public function testExactVersionMatch(): void
    {
        $rpcClient = new RpcClient(ns: 'order', service: 'OrderService', version: '1.0');
        $services = [
            ['ns' => 'order', 'service' => 'OrderService', 'version' => '', 'host' => 'wildcard'],
            ['ns' => 'order', 'service' => 'OrderService', 'version' => '1.0', 'host' => 'exact'],
        ];

        $result = $this->invokeMethod($this->configuration, 'matchServiceConfig', [$services, $rpcClient]);
        $this->assertSame('exact', $result['host']);
    }

    public function testWildcardVersionMatch(): void
    {
        $rpcClient = new RpcClient(ns: 'order', service: 'OrderService', version: '2.0');
        $services = [
            ['ns' => 'order', 'service' => 'OrderService', 'version' => '', 'host' => 'wildcard'],
        ];

        $result = $this->invokeMethod($this->configuration, 'matchServiceConfig', [$services, $rpcClient]);
        $this->assertSame('wildcard', $result['host']);
    }

    public function testNoMatchReturnsEmpty(): void
    {
        $rpcClient = new RpcClient(ns: 'user', service: 'UserService', version: '1.0');
        $services = [
            ['ns' => 'order', 'service' => 'OrderService', 'version' => '', 'host' => 'wildcard'],
        ];

        $result = $this->invokeMethod($this->configuration, 'matchServiceConfig', [$services, $rpcClient]);
        $this->assertSame([], $result);
    }

    public function testNsMismatchNoMatch(): void
    {
        $rpcClient = new RpcClient(ns: 'user', service: 'OrderService', version: '');
        $services = [
            ['ns' => 'order', 'service' => 'OrderService', 'version' => '', 'host' => 'matched'],
        ];

        $result = $this->invokeMethod($this->configuration, 'matchServiceConfig', [$services, $rpcClient]);
        $this->assertSame([], $result);
    }

    // --- envOptions 测试 ---

    public function testEnvOptionsWithNs(): void
    {
        $this->setEnv('RPC_ORDER_ORDERSERVICE__HOST', 'env-host');
        $this->setEnv('RPC_ORDER_ORDERSERVICE__PORT', '9999');

        $rpcClient = new RpcClient(ns: 'order', service: 'OrderService');
        $result = $this->invokeMethod($this->configuration, 'envOptions', [$rpcClient]);

        $this->assertSame('env-host', $result['host']);
        $this->assertSame('9999', $result['port']);
    }

    public function testEnvOptionsWithoutNs(): void
    {
        $this->setEnv('RPC_ORDERSERVICE__HOST', 'no-ns-host');

        $rpcClient = new RpcClient(service: 'OrderService');
        $result = $this->invokeMethod($this->configuration, 'envOptions', [$rpcClient]);

        $this->assertSame('no-ns-host', $result['host']);
    }

    public function testEnvOptionsWithSpecialChars(): void
    {
        // ns='App\Services' service='Order.Service' -> prefix RPC_APP_SERVICES_ORDER_SERVICE__
        $this->setEnv('RPC_APP_SERVICES_ORDER_SERVICE__HOST', 'special-host');

        $rpcClient = new RpcClient(ns: 'App\Services', service: 'Order.Service');
        $result = $this->invokeMethod($this->configuration, 'envOptions', [$rpcClient]);

        $this->assertSame('special-host', $result['host']);
    }

    public function testEnvOptionsReadProcessEnvironment(): void
    {
        // variables_order=GPCS 时 $_ENV 为空，环境变量只能通过 getenv() 读到
        $this->setProcessEnv('RPC_ORDER_ORDERSERVICE__HOST', 'process-host');

        $rpcClient = new RpcClient(ns: 'order', service: 'OrderService');
        $result = $this->invokeMethod($this->configuration, 'envOptions', [$rpcClient]);

        $this->assertSame('process-host', $result['host']);
    }

    public function testEnvOptionsReplaceHyphen(): void
    {
        // tars-generator 生成的 #[RpcClient(service: "EventBusObj", ns: "winwin-event-bus")]
        $this->setEnv('RPC_WINWIN_EVENT_BUS_EVENTBUSOBJ__PORT', '9999');

        $rpcClient = new RpcClient(ns: 'winwin-event-bus', service: 'EventBusObj');
        $result = $this->invokeMethod($this->configuration, 'envOptions', [$rpcClient]);

        $this->assertSame('9999', $result['port']);
    }

    public function testEnvOptionsEmptyWhenNoEnvSet(): void
    {
        $rpcClient = new RpcClient(ns: 'order', service: 'OrderService');
        $result = $this->invokeMethod($this->configuration, 'envOptions', [$rpcClient]);

        $this->assertSame([], $result);
    }

    public function testServiceMismatchNoMatch(): void
    {
        $rpcClient = new RpcClient(ns: 'order', service: 'UserService', version: '');
        $services = [
            ['ns' => 'order', 'service' => 'OrderService', 'version' => '', 'host' => 'matched'],
        ];

        $result = $this->invokeMethod($this->configuration, 'matchServiceConfig', [$services, $rpcClient]);
        $this->assertSame([], $result);
    }

    public function testExactVersionPriorityOverWildcard(): void
    {
        $rpcClient = new RpcClient(ns: 'order', service: 'OrderService', version: '1.0');
        $services = [
            ['ns' => 'order', 'service' => 'OrderService', 'version' => '', 'host' => 'wildcard'],
            ['ns' => 'order', 'service' => 'OrderService', 'version' => '1.0', 'host' => 'exact'],
        ];

        $result = $this->invokeMethod($this->configuration, 'matchServiceConfig', [$services, $rpcClient]);
        $this->assertSame('exact', $result['host']);
    }

    // --- getDefinitions 默认配置测试 ---

    public function testDefaultConfigMerge(): void
    {
        $config = Config::create();
        $this->configuration->setConfig($config);
        $this->configuration->getDefinitions();

        $rpcConfig = $config->get('application.rpc', []);
        $this->assertSame('http', $rpcConfig['default']['protocol']);
        $this->assertSame('tars', $rpcConfig['default']['serialization']);
        // host 缺省表示「零配置寻址」：以客户端自己的服务命名空间（ns）作为主机名
        $this->assertNull($rpcConfig['default']['host']);
        $this->assertSame(8000, $rpcConfig['default']['port']);
        $this->assertSame('/rpc', $rpcConfig['default']['path']);
    }

    // --- 报文格式（codec）选择 ---

    public function testTarsClientUsesTarsCodec(): void
    {
        [, $codec] = $this->createExecutor(new RpcClient(service: 'IpObj', serialization: 'tars'));

        $this->assertInstanceOf(TarsHttpJsonRpcCodec::class, $codec);
    }

    public function testTarsConfigSelectsTarsCodecForDefaultClient(): void
    {
        [, $codec] = $this->createExecutor(new RpcClient(service: 'IpObj'), ['default' => ['serialization' => 'tars']]);

        $this->assertInstanceOf(TarsHttpJsonRpcCodec::class, $codec);
    }

    public function testDefaultClientUsesTarsCodec(): void
    {
        // 默认报文格式与 v0.8 服务协议保持一致（TARS），服务端无需额外配置
        [, $codec] = $this->createExecutor(new RpcClient(service: 'IpObj'));

        $this->assertInstanceOf(TarsHttpJsonRpcCodec::class, $codec);
    }

    public function testStrictJsonRpcCanBeSelectedViaConfig(): void
    {
        [, $codec] = $this->createExecutor(
            new RpcClient(service: 'IpObj'),
            ['default' => ['serialization' => 'jsonrpc']]
        );

        $this->assertInstanceOf(HttpJsonRpcCodec::class, $codec);
        $this->assertNotInstanceOf(TarsHttpJsonRpcCodec::class, $codec);
    }

    public function testUnknownSerializationFallsBackToJsonRpc(): void
    {
        [, $codec] = $this->createExecutor(new RpcClient(service: 'IpObj'), ['default' => ['serialization' => 'hessian']]);

        $this->assertInstanceOf(HttpJsonRpcCodec::class, $codec);
        $this->assertNotInstanceOf(TarsHttpJsonRpcCodec::class, $codec);
    }

    public function testCodecSupportsTlsTransport(): void
    {
        [, $codec] = $this->createExecutor(new RpcClient(service: 'IpObj', serialization: 'tars'));

        $this->assertTrue($codec->supports('https', 'jsonrpc'));
        $this->assertTrue($codec->supports('https', 'tars'));
    }

    // --- 服务发现接线 ---

    public function testServiceDiscoveryDisabledByDefault(): void
    {
        $factory = $this->createExecutorFactory(new RpcClient(service: 'IpObj'));

        $classNames = array_map('get_class', $this->getMiddlewares($factory));

        $this->assertNotContains(ServiceDiscovery::class, $classNames);
    }

    public function testServiceDiscoveryMiddlewareAddedWhenEnabled(): void
    {
        $factory = $this->createExecutorFactory(new RpcClient(service: 'IpObj'), [
            'default' => [
                'service_discovery' => [
                    'enabled' => true,
                    'services' => ['demo:demo.DemoService:1.0' => ['http://10.0.0.1:8080']],
                ],
            ],
        ]);

        $middlewares = $this->getMiddlewares($factory);

        // 服务发现必须位于链首：它要赶在 codec 编码之前把解析出的地址写入请求
        $this->assertNotEmpty($middlewares);
        $this->assertInstanceOf(ServiceDiscovery::class, $middlewares[0]);
    }

    public function testServiceDiscoveryEnabledByEnvironmentVariables(): void
    {
        // 默认块写在 application.rpc.service_discovery 顶层时环境变量永远不生效：
        // 读取端只看合并进 default 的配置，该用例固化环境变量路径
        putenv('RPC_SERVICE_DISCOVERY_ENABLED=true');
        try {
            $factory = $this->createExecutorFactory(new RpcClient(service: 'IpObj'));

            $classNames = array_map('get_class', $this->getMiddlewares($factory));

            $this->assertContains(ServiceDiscovery::class, $classNames);
        } finally {
            putenv('RPC_SERVICE_DISCOVERY_ENABLED');
        }
    }

    public function testDnsServiceDiscoveryMiddlewareAddedWhenEnabled(): void
    {
        $factory = $this->createExecutorFactory(new RpcClient(service: 'IpObj'), [
            'default' => [
                'service_discovery' => [
                    'enabled' => true,
                    'type' => 'dns',
                ],
            ],
        ]);

        $middlewares = $this->getMiddlewares($factory);

        $this->assertNotEmpty($middlewares);
        $this->assertInstanceOf(ServiceDiscovery::class, $middlewares[0]);
    }

    public function testDnsServiceDiscoveryDefaultsToHttpProtocol(): void
    {
        // 走装配路径验证：未配置 protocol 时 DNS 服务发现必须产出 http endpoint。
        // CodecRegistry 只有 HTTP codec，tcp endpoint 会在 codec 查找时抛
        // "No request codec found"
        $factory = $this->createExecutorFactory(new RpcClient(service: 'IpObj'), [
            'default' => [
                'service_discovery' => [
                    'enabled' => true,
                    'type' => 'dns',
                ],
            ],
        ]);

        $discovery = $this->getMiddlewares($factory)[0];
        $this->assertInstanceOf(ServiceDiscovery::class, $discovery);

        $resolver = (new \ReflectionProperty($discovery, 'serviceResolver'))->getValue($discovery);
        $this->assertInstanceOf(DnsServiceResolver::class, $resolver);
        $this->assertSame('http', (new \ReflectionProperty($resolver, 'protocol'))->getValue($resolver));
    }

    private function createExecutorFactory(RpcClient $rpcClient, array $rpcConfig = []): RpcExecutorFactory
    {
        $this->configuration->setConfig(Config::create(['application' => ['rpc' => $rpcConfig]]));
        // 与容器构建一致：先走 getDefinitions() 填充 application.rpc 的默认值
        $this->configuration->getDefinitions();
        $container = new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                // 测试容器需要提供生产环境由 ReflectionConfiguration 注册的服务
                if (\Psr\SimpleCache\CacheInterface::class === $id) {
                    return new \kuiper\cache\ArrayCache();
                }

                return \kuiper\reflection\ReflectionDocBlockFactoryInterface::class === $id
                    ? \kuiper\reflection\ReflectionDocBlockFactory::getInstance()
                    : new Serializer();
            }

            public function has(string $id): bool
            {
                return true;
            }
        };

        /** @var RpcExecutorFactory $factory */
        return $this->invokeMethod($this->configuration, 'createExecutorFactory', [$container, $rpcClient]);
    }

    /**
     * @return MiddlewareInterface[]
     */
    private function getMiddlewares(RpcExecutorFactory $factory): array
    {
        return (new \ReflectionProperty($factory, 'middlewares'))->getValue($factory);
    }

    // --- endpoint ---

    public function testConfiguredHostPortPathReachRequestUrl(): void
    {
        [$request, $codec] = $this->createExecutor(
            new RpcClient(service: 'IpObj'),
            ['default' => ['host' => '10.9.8.7', 'port' => 18081, 'path' => '/jsonrpc']]
        );

        $this->assertSame('http://10.9.8.7:18081/jsonrpc', (string) $request->getEndpoint());
        $this->assertSame('http://10.9.8.7:18081/jsonrpc', $codec->encodeRequest($request)->getUri());
    }

    public function testEnvOverridesEndpoint(): void
    {
        $this->setEnv('RPC_IPOBJ__HOST', 'env-host');
        $this->setEnv('RPC_IPOBJ__PORT', '19090');

        [$request] = $this->createExecutor(
            new RpcClient(service: 'IpObj'),
            ['default' => ['host' => '10.9.8.7', 'port' => 18081, 'path' => '/rpc']]
        );

        $this->assertSame('http://env-host:19090/rpc', (string) $request->getEndpoint());
    }

    public function testServiceConfigOverridesDefault(): void
    {
        [$request] = $this->createExecutor(
            new RpcClient(ns: 'winwin', service: 'IpObj'),
            [
                'default' => ['host' => '10.9.8.7', 'port' => 18081],
                'services' => [['ns' => 'winwin', 'service' => 'IpObj', 'version' => '', 'host' => 'svc-host', 'path' => '/svc']],
            ]
        );

        // 未覆盖的字段沿用 default
        $this->assertSame('http://svc-host:18081/svc', (string) $request->getEndpoint());
    }

    public function testTlsFromEnvStringSelectsScheme(): void
    {
        $this->setEnv('RPC_IPOBJ__TLS', 'true');
        [$request, $codec] = $this->createExecutor(new RpcClient(service: 'IpObj', serialization: 'tars'));
        $this->assertSame('https://localhost:8000/rpc', (string) $request->getEndpoint());
        $this->assertSame('https://localhost:8000/rpc', $codec->encodeRequest($request)->getUri());

        // 字符串 "false" 不能被当成真值
        $this->setEnv('RPC_IPOBJ__TLS', 'false');
        [$request] = $this->createExecutor(new RpcClient(service: 'IpObj'));
        $this->assertSame('http://localhost:8000/rpc', (string) $request->getEndpoint());
    }

    public function testPort443SelectsHttps(): void
    {
        [$request] = $this->createExecutor(new RpcClient(service: 'IpObj'), ['default' => ['port' => 443]]);

        $this->assertSame('https://localhost:443/rpc', (string) $request->getEndpoint());
    }

    public function testEnvOverridesDefaultWhenNoServicesConfigured(): void
    {
        // 生产调用方可以完全不配置 application.rpc.services，只靠环境变量指定服务地址
        $this->setEnv('RPC_IPOBJ__HOST', '10.0.0.10');
        $this->setEnv('RPC_IPOBJ__PORT', '9000');
        $this->setEnv('RPC_IPOBJ__SERIALIZATION', 'tars');

        [$request, $codec] = $this->createExecutor(new RpcClient(service: 'IpObj', serialization: 'tars'));

        $this->assertSame('http://10.0.0.10:9000/rpc', (string) $request->getEndpoint());
        $this->assertInstanceOf(TarsHttpJsonRpcCodec::class, $codec);
    }

    public function testUnsupportedProtocolIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported RPC protocol');

        $this->createExecutor(new RpcClient(service: 'IpObj'), ['default' => ['protocol' => 'tcp']]);
    }

    // --- 零配置寻址：未配置 host 时以服务命名空间（ns）作为主机名 ---

    /**
     * v0.8 的零配置寻址语义：客户端只写 #[RpcClient(ns: 'winwin-corp')]，
     * 未配置 host/endpoint 时请求发往 ns 主机名（k8s headless Service 同名），
     * 端口默认 8000（与 v0.8 的 JSONRPC_DEFAULT_PORT 一致）.
     */
    public function testHostFallsBackToNamespaceWhenNotConfigured(): void
    {
        $endpoint = $this->createEndpointFor(new RpcClient(ns: 'winwin-corp', service: 'CorpObj'));

        $this->assertSame('winwin-corp', $endpoint->getHost());
        $this->assertSame(8000, $endpoint->getPort());
        $this->assertSame('/rpc', $endpoint->getPath());
        $this->assertSame('http://winwin-corp:8000/rpc', (string) $endpoint);
    }

    /**
     * ns 兜底要作用到真实请求地址上，而不只是出现在配置数组里.
     */
    public function testRequestUriUsesNamespaceHost(): void
    {
        [$request, $codec] = $this->createExecutor(new RpcClient(ns: 'winwin-corp', service: 'CorpObj'));

        $this->assertSame('http://winwin-corp:8000/rpc', (string) $request->getEndpoint());
        $this->assertSame('http://winwin-corp:8000/rpc', $codec->encodeRequest($request)->getUri());
    }

    public function testConfiguredHostIsNotOverriddenByNamespace(): void
    {
        $endpoint = $this->createEndpointFor(
            new RpcClient(ns: 'winwin-corp', service: 'CorpObj'),
            '',
            ['default' => ['host' => '10.9.8.7', 'port' => 18081]]
        );

        $this->assertSame('10.9.8.7', $endpoint->getHost());
        $this->assertSame(18081, $endpoint->getPort());
    }

    public function testServiceConfigHostOverridesNamespaceFallback(): void
    {
        $endpoint = $this->createEndpointFor(
            new RpcClient(ns: 'winwin-corp', service: 'CorpObj'),
            '',
            ['services' => [['ns' => 'winwin-corp', 'service' => 'CorpObj', 'version' => '', 'host' => 'svc-host']]]
        );

        $this->assertSame('svc-host', $endpoint->getHost());
        $this->assertSame(8000, $endpoint->getPort());
    }

    public function testEnvHostOverridesNamespaceFallback(): void
    {
        $this->setEnv('RPC_WINWIN_CORP_CORPOBJ__HOST', 'env-host');

        $endpoint = $this->createEndpointFor(new RpcClient(ns: 'winwin-corp', service: 'CorpObj'));

        $this->assertSame('env-host', $endpoint->getHost());
    }

    public function testAttributeEndpointOverridesNamespaceFallback(): void
    {
        $endpoint = $this->createEndpointFor(
            new RpcClient(ns: 'winwin-corp', service: 'CorpObj', endpoint: 'http://attr-host:19090/rpc')
        );

        $this->assertSame('attr-host', $endpoint->getHost());
        $this->assertSame(19090, $endpoint->getPort());
    }

    public function testDefaultPortIsConfigurable(): void
    {
        $endpoint = $this->createEndpointFor(
            new RpcClient(ns: 'winwin-corp', service: 'CorpObj'),
            '',
            ['default' => ['port' => 9000]]
        );

        $this->assertSame('winwin-corp', $endpoint->getHost());
        $this->assertSame(9000, $endpoint->getPort());
    }

    public function testEnvPortOverridesDefaultPort(): void
    {
        $this->setEnv('RPC_WINWIN_CORP_CORPOBJ__PORT', '9001');

        $endpoint = $this->createEndpointFor(new RpcClient(ns: 'winwin-corp', service: 'CorpObj'));

        $this->assertSame('winwin-corp', $endpoint->getHost());
        $this->assertSame(9001, $endpoint->getPort());
    }

    public function testEmptyNamespaceFallsBackToLocalhost(): void
    {
        // 接口没写 ns 时没有可用的主机名，回退 localhost（v0.9 之前的默认）
        $endpoint = $this->createEndpointFor(new RpcClient(service: 'CorpObj'));

        $this->assertSame('localhost', $endpoint->getHost());
        $this->assertSame(8000, $endpoint->getPort());
    }

    public function testNamespaceAsHostMiddlewareIsWired(): void
    {
        // 运行时兜底中间件默认挂到客户端链上：endpoint host 为空时用命名空间补齐
        $factory = $this->createExecutorFactory(new RpcClient(ns: 'winwin-corp', service: 'CorpObj'));

        $classNames = array_map('get_class', $this->getMiddlewares($factory));

        $this->assertContains(NamespaceAsHost::class, $classNames);
    }

    // --- 辅助方法 ---

    /**
     * 用真实的 RpcClientConfiguration 构造执行器，取出它携带的请求与请求 codec.
     *
     * @param array<string, mixed> $rpcConfig `application.rpc` 下的配置
     *
     * @return array{RpcRequestInterface, RequestCodecInterface&ResponseCodecInterface}
     */
    private function createExecutor(RpcClient $rpcClient, array $rpcConfig = []): array
    {
        $this->configuration->setConfig(Config::create(['application' => ['rpc' => $rpcConfig]]));
        // 与容器构建一致：先走 getDefinitions() 填充 application.rpc 的默认值
        $this->configuration->getDefinitions();
        $container = new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                // 测试容器需要提供生产环境由 ReflectionConfiguration 注册的服务
                return \kuiper\reflection\ReflectionDocBlockFactoryInterface::class === $id
                    ? \kuiper\reflection\ReflectionDocBlockFactory::getInstance()
                    : new Serializer();
            }

            public function has(string $id): bool
            {
                return true;
            }
        };

        /** @var RpcExecutorFactory $factory */
        $factory = $this->invokeMethod($this->configuration, 'createExecutorFactory', [$container, $rpcClient]);
        $executor = $factory->createExecutor(new \stdClass(), 'query', ['ip' => '1.1.1.1']);
        /** @var RpcRequestInterface $request */
        $request = (new \ReflectionProperty($executor, 'request'))->getValue($executor);

        $handler = (new \ReflectionProperty($factory, 'handler'))->getValue($factory);
        /** @var CodecRegistry $registry */
        $registry = (new \ReflectionProperty($handler, 'codecRegistry'))->getValue($handler);
        $serialization = $request->getAttribute('serialization');
        /** @var RequestCodecInterface&ResponseCodecInterface $codec */
        $codec = $registry->getRequestCodec('http', is_string($serialization) ? $serialization : 'jsonrpc');

        return [$request, $codec];
    }

    // --- v0.8 兼容 ---

    /**
     * v0.8 的客户端地址约定（JSONRPC_CLIENT_{接口全类名}__ENDPOINT，完整 URL）
     * 必须真的作用到请求地址上，而不只是出现在配置数组里。
     */
    public function testLegacyEndpointEnvIsUsedAsRequestAddress(): void
    {
        $rpcClient = new RpcClient(service: 'IpObj', ns: 'winwin-ip');
        $this->setEnv(
            'JSONRPC_CLIENT_WINWIN_IP_CLIENT_INTEGRATION_IP_IPSERVANT__ENDPOINT',
            'http://legacy-host:18081/legacy-rpc'
        );

        $endpoint = $this->createEndpointFor($rpcClient, 'winwin\\ip\\client\\integration\\ip\\IpServant');

        $this->assertSame('legacy-host', $endpoint->getHost());
        $this->assertSame(18081, $endpoint->getPort());
        $this->assertSame('/legacy-rpc', $endpoint->getPath());
    }

    /**
     * attribute 上的 endpoint（v0.8 的 #[RpcClient(endpoint: ...)]）同样要作用到请求地址上。
     */
    public function testAttributeEndpointIsUsedAsRequestAddress(): void
    {
        $rpcClient = new RpcClient(service: 'IpObj', ns: 'winwin-ip', endpoint: 'http://attr-host:19090/rpc');

        $endpoint = $this->createEndpointFor($rpcClient);

        $this->assertSame('attr-host', $endpoint->getHost());
        $this->assertSame(19090, $endpoint->getPort());
        $this->assertSame('/rpc', $endpoint->getPath());
    }

    /**
     * 环境变量优先于 attribute 上的 endpoint。
     */
    public function testEnvOverridesAttributeEndpoint(): void
    {
        $rpcClient = new RpcClient(service: 'IpObj', ns: 'winwin-ip', endpoint: 'http://attr-host:19090/rpc');
        $this->setEnv('RPC_WINWIN_IP_IPOBJ__HOST', 'env-host');
        $this->setEnv('RPC_WINWIN_IP_IPOBJ__PORT', '19091');

        $endpoint = $this->createEndpointFor($rpcClient);

        $this->assertSame('env-host', $endpoint->getHost());
        $this->assertSame(19091, $endpoint->getPort());
    }

    /**
     * v0.8 的 ENDPOINT 环境变量优先于 attribute 上的 endpoint。
     */
    public function testLegacyEnvOverridesAttributeEndpoint(): void
    {
        $rpcClient = new RpcClient(service: 'IpObj', ns: 'winwin-ip', endpoint: 'http://attr-host:19090/rpc');
        $this->setEnv(
            'JSONRPC_CLIENT_WINWIN_IP_CLIENT_INTEGRATION_IP_IPSERVANT__ENDPOINT',
            'http://legacy-host:18081/'
        );

        $endpoint = $this->createEndpointFor($rpcClient, 'winwin\\ip\\client\\integration\\ip\\IpServant');

        $this->assertSame('legacy-host', $endpoint->getHost());
        $this->assertSame(18081, $endpoint->getPort());
    }

    /**
     * 走完整的配置解析，得到最终生效的服务地址.
     *
     * @param array<string, mixed> $rpcConfig `application.rpc` 下的配置
     */
    private function createEndpointFor(RpcClient $rpcClient, string $interfaceName = '', array $rpcConfig = []): Endpoint
    {
        $this->configuration->setConfig(Config::create(
            [] === $rpcConfig ? [] : ['application' => ['rpc' => $rpcConfig]]
        ));
        $this->configuration->getDefinitions();
        $container = new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                // 测试容器需要提供生产环境由 ReflectionConfiguration 注册的服务
                return \kuiper\reflection\ReflectionDocBlockFactoryInterface::class === $id
                    ? \kuiper\reflection\ReflectionDocBlockFactory::getInstance()
                    : new Serializer();
            }

            public function has(string $id): bool
            {
                return true;
            }
        };

        /** @var RpcExecutorFactory $factory */
        $factory = $this->invokeMethod($this->configuration, 'createExecutorFactory', [$container, $rpcClient, $interfaceName]);
        $requestFactory = (new \ReflectionProperty($factory, 'rpcRequestFactory'))->getValue($factory);

        /** @var Endpoint $endpoint */
        $endpoint = (new \ReflectionProperty($requestFactory, 'endpoint'))->getValue($requestFactory);

        return $endpoint;
    }

    public function testPositionalArgumentsMatchV08Order(): void
    {
        // 位置顺序与 v0.8 一致（service, version, ns），v0.8 的位置传参代码升级后语义不变
        $rpcClient = new RpcClient('IpObj', '1.0', 'winwin-ip');

        $this->assertSame('IpObj', $rpcClient->getService());
        $this->assertSame('1.0', $rpcClient->getVersion());
        $this->assertSame('winwin-ip', $rpcClient->getNamespace());
    }

    public function testLegacyJsonRpcClientEnvPrefixIsSupported(): void
    {
        // v0.8 的约定：JSONRPC_CLIENT_{接口全类名大写}__ENDPOINT（完整 URL）
        $rpcClient = new RpcClient(ns: 'winwin-ip', service: 'IpObj');
        $this->setEnv('JSONRPC_CLIENT_WINWIN_IP_CLIENT_INTEGRATION_IP_IPSERVANT__ENDPOINT', 'http://127.0.0.1:8000/rpc');

        $result = $this->invokeMethod($this->configuration, 'envOptions', [$rpcClient, 'winwin\\ip\\client\\integration\\ip\\IpServant']);

        // 完整 URL 被归一化成 host / port / path，与 v0.9 的地址选项一致
        $this->assertSame('127.0.0.1', $result['host']);
        $this->assertSame(8000, $result['port']);
        $this->assertSame('/rpc', $result['path']);
    }

    public function testNewEnvPrefixTakesPriorityOverLegacyOne(): void
    {
        $rpcClient = new RpcClient(ns: 'winwin-ip', service: 'IpObj');
        $this->setEnv('RPC_WINWIN_IP_IPOBJ__HOST', 'new-host');
        $this->setEnv('JSONRPC_CLIENT_WINWIN_IP_CLIENT_INTEGRATION_IP_IPSERVANT__HOST', 'legacy-host');

        $result = $this->invokeMethod($this->configuration, 'envOptions', [$rpcClient, 'winwin\\ip\\client\\integration\\ip\\IpServant']);

        $this->assertSame('new-host', $result['host']);
    }

    public function testAttributeEndpointIsUsedAsDefaultAddress(): void
    {
        // v0.8 的 #[RpcClient(endpoint: '...')] 在 v0.9 仍然生效
        $rpcClient = new RpcClient(ns: 'winwin-ip', service: 'IpObj', endpoint: 'http://legacy-host:9000/rpc');

        $parsed = $this->invokeMethod($this->configuration, 'parseEndpoint', ['http://legacy-host:9000/rpc']);

        $this->assertSame('legacy-host', $parsed['host']);
        $this->assertSame(9000, $parsed['port']);
        $this->assertSame('/rpc', $parsed['path']);
    }

    public function testAttributeExposesV08Accessors(): void
    {
        // v0.8 的 getNamespace() / getEndpoint() / getProtocol() 在 v0.9 仍可用
        $rpcClient = new RpcClient(ns: 'winwin-ip', service: 'IpObj', endpoint: 'http://h:1/', protocol: 'http');

        $this->assertSame('winwin-ip', $rpcClient->getNamespace());
        $this->assertSame('http://h:1/', $rpcClient->getEndpoint());
        $this->assertSame('http', $rpcClient->getProtocol());
    }

    private function setProcessEnv(string $key, string $value): void
    {
        putenv("{$key}={$value}");
        $this->processEnvKeys[] = $key;
    }

    private function setEnv(string $key, string $value): void
    {
        $_ENV[$key] = $value;
        $this->envKeys[] = $key;
    }

    private function invokeMethod(object $object, string $methodName, array $params = []): mixed
    {
        $method = new \ReflectionMethod($object, $methodName);

        return $method->invokeArgs($object, $params);
    }

    // --- createHttpClientOptions（超时配置）测试 ---

    public function testHttpClientOptionsWithoutTimeoutKeepsGuzzleDefault(): void
    {
        $options = $this->invokeMethod(
            $this->configuration,
            'createHttpClientOptions',
            [[], new Endpoint('http', 'localhost', 8080, path: '/rpc')]
        );

        $this->assertArrayNotHasKey('timeout', $options);
        $this->assertArrayNotHasKey('connect_timeout', $options);
        $this->assertFalse($options['http_errors']);
        $this->assertSame('http://localhost:8080/rpc', $options['base_uri']);
    }

    public function testHttpClientOptionsReadsTimeoutFromConfig(): void
    {
        $options = $this->invokeMethod(
            $this->configuration,
            'createHttpClientOptions',
            [['timeout' => 5, 'connect_timeout' => 2.5], new Endpoint('http', 'localhost', 8080, path: '/rpc')]
        );

        $this->assertSame(5.0, $options['timeout']);
        $this->assertSame(2.5, $options['connect_timeout']);
    }

    public function testHttpClientOptionsAcceptsNumericStringFromEnv(): void
    {
        // 环境变量读出来是字符串，同样要生效
        $options = $this->invokeMethod(
            $this->configuration,
            'createHttpClientOptions',
            [['timeout' => '3', 'connect_timeout' => '1.5'], new Endpoint('http', 'localhost', 8080, path: '/rpc')]
        );

        $this->assertSame(3.0, $options['timeout']);
        $this->assertSame(1.5, $options['connect_timeout']);
    }

    public function testHttpClientOptionsIgnoresInvalidTimeout(): void
    {
        $options = $this->invokeMethod(
            $this->configuration,
            'createHttpClientOptions',
            [['timeout' => 'not-a-number'], new Endpoint('http', 'localhost', 8080, path: '/rpc')]
        );

        $this->assertArrayNotHasKey('timeout', $options);
    }
}
