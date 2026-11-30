# RPC Client 声明式配置实现计划

**设计文档**: `docs/superpowers/specs/2026-03-31-rpc-client-configuration-design.md`
**目标**: 创建 `RpcClientConfiguration`，扫描 `#[RpcClient]` 接口并自动注册代理

## 文件结构

| 操作 | 文件 | 职责 |
|------|------|------|
| 新建 | `src/rpc/RpcClientConfiguration.php` | 配置类：扫描 #[RpcClient]，匹配 application.rpc 配置，注册代理工厂 |
| 新建 | `tests/rpc/RpcClientConfigurationTest.php` | 集成测试：验证配置匹配、代理生成、endpoint 构建 |

## Task 1: 创建 RpcClientConfiguration

创建 `src/rpc/RpcClientConfiguration.php`，实现声明式 RPC 代理注册。

### Step 1: 创建文件骨架

创建 `src/rpc/RpcClientConfiguration.php`:

```php
<?php

declare(strict_types=1);

namespace kuiper\rpc;

use function DI\factory;

use kuiper\di\attribute\Configuration;
use kuiper\di\ComponentCollection;
use kuiper\di\DefinitionConfiguration;
use kuiper\helper\ConfigAwareInterface;
use kuiper\helper\ConfigAwareTrait;
use kuiper\rpc\attribute\RpcClient;
use kuiper\rpc\client\DefaultRpcRequestHandler;
use kuiper\rpc\client\ProxyGenerator;
use kuiper\rpc\client\RpcExecutorFactory;
use kuiper\rpc\codec\CodecRegistry;
use kuiper\rpc\codec\HttpJsonRpcCodec;
use kuiper\rpc\transporter\GuzzleHttpTransporter;
use kuiper\reflection\ReflectionDocBlockFactoryInterface;
use kuiper\serializer\SerializerInterface;
use GuzzleHttp\Client;
use Psr\Container\ContainerInterface;

#[Configuration(dependsOn: [
    \kuiper\serializer\SerializerConfiguration::class,
    \kuiper\reflection\ReflectionConfiguration::class,
])]
class RpcClientConfiguration implements DefinitionConfiguration, ConfigAwareInterface
{
    use ConfigAwareTrait;

    public function getDefinitions(): array
    {
        $this->config->mergeWhenAbsent([
            'application' => [
                'rpc' => [
                    'default' => [
                        'protocol' => 'http',
                        'serialization' => 'jsonrpc',
                        'host' => 'localhost',
                        'port' => 8080,
                        'path' => '/rpc',
                    ],
                    'services' => [],
                ],
            ],
        ]);

        return $this->createRpcClientProxies();
    }

    private function createRpcClientProxies(): array
    {
        $self = $this;
        $definitions = [];
        foreach (ComponentCollection::getComponents(RpcClient::class) as $component) {
            $interfaceName = $component->getComponentClass()->getName();
            $rpcClientAttribute = $component->getComponentAttribute();
            $definitions[$interfaceName] = factory(
                function (ContainerInterface $container) use ($self, $interfaceName, $rpcClientAttribute) {
                    $executorFactory = $self->createExecutorFactory($container, $rpcClientAttribute);
                    $proxyGenerator = new ProxyGenerator($executorFactory);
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
        RpcClient $rpcClient
    ): RpcExecutorFactory {
        $rpcConfig = $this->config->get('application.rpc', []);
        $defaultConfig = $rpcConfig['default'] ?? [];

        // 从 services 数组中匹配配置
        $serviceConfig = $this->matchServiceConfig($rpcConfig['services'] ?? [], $rpcClient);

        // Env 覆盖（Env > serviceConfig > default）
        $envOptions = $this->envOptions($rpcClient);
        $config = array_merge($defaultConfig, $serviceConfig, $envOptions);

        // 构建 endpoint（使用 protocol 配置）
        $protocol = $config['protocol'] ?? 'http';
        $host = $config['host'] ?? 'localhost';
        $port = $config['port'] ?? 8080;
        $path = $config['path'] ?? '/rpc';

        if ('http' !== $protocol) {
            throw new \InvalidArgumentException("Unsupported RPC protocol: {$protocol}. v1 only supports 'http'.");
        }

        $scheme = (($config['tls'] ?? false) || 443 === $port) ? 'https' : 'http';
        $endpoint = "{$scheme}://{$host}:{$port}{$path}";

        // 创建 transporter
        $httpClient = new Client(['base_uri' => $endpoint]);
        $transporter = new GuzzleHttpTransporter($httpClient);

        // 创建 handler（支持序列化类型）
        $codecRegistry = new CodecRegistry($this->createCodecs($rpcClient));
        $handler = new DefaultRpcRequestHandler($transporter, $codecRegistry);

        // 获取依赖
        $serializer = $container->get(SerializerInterface::class);
        $reflectionFactory = $container->get(ReflectionDocBlockFactoryInterface::class);

        return new RpcExecutorFactory(
            $handler,
            [],
            null,
            $serializer,
            $reflectionFactory,
        );
    }

    private function createCodecs(RpcClient $rpcClient): array
    {
        $serialization = $rpcClient->getSerialization() ?: 'jsonrpc';

        return match ($serialization) {
            'jsonrpc' => [new HttpJsonRpcCodec()],
            default => [new HttpJsonRpcCodec()],
        };
    }

    /**
     * 从 services 数组中匹配配置（匹配 ns + service，version 精确匹配优先）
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

    private function envOptions(RpcClient $rpcClient): array
    {
        // 格式: RPC_{NS}_{SERVICE}__{KEY}
        $parts = array_filter([$rpcClient->getNs(), $rpcClient->getService()]);
        $prefix = 'RPC_' . str_replace(['.', '\\'], '_', strtoupper(implode('_', $parts))) . '__';
        $options = [];
        foreach ($_ENV as $key => $value) {
            if (str_starts_with($key, $prefix)) {
                $name = strtolower(substr($key, strlen($prefix)));
                $options[$name] = $value;
            }
        }

        return $options;
    }
}
```

### Step 2: 验证语法

```bash
php -l src/rpc/RpcClientConfiguration.php
```

### Step 3: 运行现有测试确保无回归

```bash
./vendor/bin/phpunit tests/rpc/ 2>&1 | tail -5
```

预期：所有现有测试通过（此文件是新文件，不影响现有测试）。

### Step 4: 提交

```bash
git add src/rpc/RpcClientConfiguration.php
git commit -m "feat(rpc): add RpcClientConfiguration for declarative proxy injection

Scans #[RpcClient] interfaces, matches application.rpc.services config,
creates GuzzleHttpTransporter and registers proxy factories in DI container."
```

---

## Task 2: 创建集成测试

创建 `tests/rpc/RpcClientConfigurationTest.php`，验证配置匹配逻辑。

### Step 1: 创建测试文件

创建 `tests/rpc/RpcClientConfigurationTest.php`:

```php
<?php

declare(strict_types=1);

namespace kuiper\rpc\tests;

use kuiper\helper\Config;
use kuiper\rpc\attribute\RpcClient;
use kuiper\rpc\RpcClientConfiguration;
use PHPUnit\Framework\TestCase;

class RpcClientConfigurationTest extends TestCase
{
    private RpcClientConfiguration $configuration;

    protected function setUp(): void
    {
        $this->configuration = new RpcClientConfiguration();
        $this->configuration->setConfig(Config::create());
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
        $_ENV['RPC_ORDER_ORDERSERVICE__HOST'] = 'env-host';
        $_ENV['RPC_ORDER_ORDERSERVICE__PORT'] = '9999';

        $rpcClient = new RpcClient(ns: 'order', service: 'OrderService');
        $result = $this->invokeMethod($this->configuration, 'envOptions', [$rpcClient]);

        $this->assertSame('env-host', $result['host']);
        $this->assertSame('9999', $result['port']);

        unset($_ENV['RPC_ORDER_ORDERSERVICE__HOST'], $_ENV['RPC_ORDER_ORDERSERVICE__PORT']);
    }

    public function testEnvOptionsWithoutNs(): void
    {
        $_ENV['RPC_ORDERSERVICE__HOST'] = 'no-ns-host';

        $rpcClient = new RpcClient(service: 'OrderService');
        $result = $this->invokeMethod($this->configuration, 'envOptions', [$rpcClient]);

        $this->assertSame('no-ns-host', $result['host']);

        unset($_ENV['RPC_ORDERSERVICE__HOST']);
    }

    // --- getDefinitions 默认配置测试 ---

    public function testDefaultConfigMerge(): void
    {
        $config = Config::create();
        $this->configuration->setConfig($config);
        $this->configuration->getDefinitions();

        $rpcConfig = $config->get('application.rpc', []);
        $this->assertSame('http', $rpcConfig['default']['protocol']);
        $this->assertSame('jsonrpc', $rpcConfig['default']['serialization']);
        $this->assertSame('localhost', $rpcConfig['default']['host']);
        $this->assertSame(8080, $rpcConfig['default']['port']);
        $this->assertSame('/rpc', $rpcConfig['default']['path']);
    }

    // --- 辅助方法 ---

    private function invokeMethod(object $object, string $methodName, array $params = []): mixed
    {
        $method = new \ReflectionMethod($object, $methodName);

        return $method->invokeArgs($object, $params);
    }
}
```

### Step 2: 运行测试

```bash
./vendor/bin/phpunit tests/rpc/RpcClientConfigurationTest.php
```

预期：所有测试通过。

### Step 3: 提交

```bash
git add tests/rpc/RpcClientConfigurationTest.php
git commit -m "test: add RpcClientConfiguration unit tests

Verify service config matching, version priority, env options, and default config."
```

---

## 验收标准

- [ ] `RpcClientConfiguration` 正确扫描 `#[RpcClient]` 接口
- [ ] `application.rpc.services` 通过 ns+service+version 匹配
- [ ] 未匹配时使用 `default` 配置
- [ ] 空版本通配匹配优先级低于精确版本
- [ ] 非 http protocol 抛出异常
- [ ] Env 覆盖格式 `RPC_{NS}_{SERVICE}__{KEY}` 正确
- [ ] 所有现有测试通过
