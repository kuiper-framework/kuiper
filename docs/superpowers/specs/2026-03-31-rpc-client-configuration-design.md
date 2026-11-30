# RPC Client 声明式配置设计方案

**日期**: 2026-03-31
**目标**: 实现声明式 RPC 代理注入 — `#[RpcClient]` 标注的接口由 DI 容器自动生成代理并注入

## 背景

当前 RPC Client 调用链路需要使用者手动构建：

```php
// 手动创建
$httpClient = new \GuzzleHttp\Client();
$transporter = new GuzzleHttpTransporter($httpClient);
$handler = new DefaultRpcRequestHandler($transporter, new CodecRegistry([new HttpJsonRpcCodec()]));
$serializer = new Serializer(null, [\DateTimeImmutable::class => new DateTimeNormalizer()]);
$executorFactory = new RpcExecutorFactory($handler, [], null, $serializer, null);
$proxyGenerator = new ProxyGenerator($executorFactory);
$proxy = $proxyGenerator->generate(MyServiceInterface::class);
```

**目标**：改为声明式，由容器自动处理：

```php
// 用户只需声明
#[RpcClient(service: 'OrderService', ns: 'App\\Services')]
interface OrderServiceInterface { ... }

// 消费者直接注入
class OrderController {
    public function __construct(private OrderServiceInterface $orderService) {}
}
```

## 整体架构

### 调用链路

```
用户代码: #[RpcClient(service: 'OrderService')]
  ↓
容器初始化:
  ComponentCollection 扫描 #[RpcClient] 属性
    → RpcClientConfiguration.createRpcClientProxy()
      → 读取 application.rpc 配置（default + services）
      → 从 services 中匹配 ns/service/version → 获取 endpoint
      → 创建 GuzzleHttpTransporter(endpoint)
      → 创建 RpcExecutorFactory(transporter, serializer, reflectionFactory)
      → 创建 ProxyGenerator 生成代理类
      → 注册 interfaceName → proxyInstance
    → DI 容器注入到消费者
```

### 配置结构

#### `#[RpcClient]` 属性（已有）

```php
#[\Attribute(\Attribute::TARGET_CLASS)]
class RpcClient extends Component
{
    public function __construct(
        private readonly string $ns = '',      // 命名空间
        private readonly string $service = '',  // 服务名
        private readonly string $version = '',  // 版本（预留，后续支持版本路由）
        private readonly string $serialization = 'jsonrpc',
        private readonly ?string $name = null,
    ) {}
}
```

#### `application.rpc` 配置

对齐架构文档（`docs/ideas/rpc.md` §7.1）的配置结构：

```php
// application.rpc 配置结构
[
    'default' => [
        'protocol' => 'http',         // 传输协议：http（v1 仅支持 http）
        'serialization' => 'jsonrpc', // 序列化方式：jsonrpc
        'host' => 'localhost',        // 默认主机
        'port' => 8080,               // 默认端口
        'path' => '/rpc',             // 默认路径
    ],
    'services' => [
        [
            'ns' => 'order',                      // 命名空间（匹配 #[RpcClient(ns:)]）
            'service' => 'order.OrderService',     // 服务名（匹配 #[RpcClient(service:)]）
            'version' => '2.1.0',                  // 版本（匹配 #[RpcClient(version:)]）
            'host' => 'order-service.internal',    // 覆盖 default.host
            'port' => 8080,                        // 覆盖 default.port
            'path' => '/api/v1/rpc',               // 覆盖 default.path
        ],
    ],
]
```

**配置匹配规则**：
1. `#[RpcClient]` 属性的 `ns` + `service` + `version` 与 `services` 数组条目匹配
2. 匹配到的 service 条目覆盖 `default` 中的字段
3. 未匹配到 service 条目时使用 `default` 配置
4. **版本匹配优先级**：精确版本匹配优先于空版本（`version: ''` 匹配所有）。多条目匹配时，非空 version 条目优先

> **注**：架构文档 `docs/ideas/rpc.md` §7.1 中 `services` 仅定义 `ns/service/version` 元信息。
> 本设计在 v1 中扩展了 `host/port/path` 字段用于直连 endpoint（无服务发现）。
> 后续引入 ServiceDiscoveryMiddleware 后，这些字段将由服务发现自动填充。

**Env 覆盖**：格式 `RPC_{NS}_{SERVICE}__{KEY}`（NS 和 SERVICE 中的 `.` 和 `\` 会被替换为 `_`）
- `RPC_ORDER_ORDERSERVICE__HOST=staging-order.internal`
- `RPC_ORDER_ORDERSERVICE__PORT=9090`

### 组件职责

| 组件 | 职责 |
|------|------|
| `RpcClientConfiguration` | 扫描 `#[RpcClient]` 接口，匹配 `application.rpc.services` 配置，注册代理工厂到容器 |
| `RpcExecutorFactory` | 已有 — 创建 RpcExecutor |
| `RpcRequestFactory` | 已有 — 构建 RPC 请求，序列化 DTO 参数 |
| `RpcExecutor` | 已有 — 执行 RPC，反序列化返回值 |
| `ProxyGenerator` | 已有 — 生成代理类 |
| `GuzzleHttpTransporter` | 已有 — HTTP 传输 |
| `Endpoint` | 已有 — 传输层端点（protocol/host/port/timeout） |

## 详细设计

### 1. RpcClientConfiguration

```php
<?php
namespace kuiper\rpc;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Configuration;
use kuiper\di\ComponentCollection;
use kuiper\di\DefinitionConfiguration;
use kuiper\helper\ConfigAwareInterface;
use kuiper\helper\ConfigAwareTrait;
use kuiper\http\client\attribute\HttpClient;
use kuiper\reflection\ReflectionDocBlockFactoryInterface;
use kuiper\rpc\attribute\RpcClient;
use kuiper\rpc\client\DefaultRpcRequestHandler;
use kuiper\rpc\client\ProxyGenerator;
use kuiper\rpc\client\RpcExecutorFactory;
use kuiper\rpc\codec\CodecInterface;
use kuiper\rpc\codec\CodecRegistry;
use kuiper\rpc\codec\HttpJsonRpcCodec;
use kuiper\rpc\transporter\GuzzleHttpTransporter;
use kuiper\serializer\SerializerInterface;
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
                    $executorFactory = $self->createExecutorFactory($container, $interfaceName, $rpcClientAttribute);
                    $proxyGenerator = new ProxyGenerator($executorFactory);
                    $generated = $proxyGenerator->generate($interfaceName);
                    $generated->eval();

                    return new $generated->getClassName()($executorFactory);
                }
            );
        }

        return $definitions;
    }

    private function createExecutorFactory(
        ContainerInterface $container,
        string $interfaceName,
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

        if ($protocol !== 'http') {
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
            null, // rpcRequestFactory
            $serializer,
            $reflectionFactory,
        );
    }

    /**
     * @return CodecInterface[]
     */
    private function createCodecs(RpcClient $rpcClient): array
    {
        $codecs = [];
        $serialization = $rpcClient->getSerialization() ?: 'jsonrpc';

        return match ($serialization) {
            'jsonrpc' => [new HttpJsonRpcCodec()],
            // 其他序列化类型（如 protobuf）可在此扩展
            default => [new HttpJsonRpcCodec()],
        };
    }

    /**
     * 从 services 数组中匹配配置（匹配 ns + service，version 精确匹配优先）
     *
     * 优先级：精确 version 匹配 > 空 version（通配）> 不匹配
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

### 2. `#[RpcClient]` 属性（保持不变）

当前 `#[RpcClient]` 属性已支持 `ns`、`service`、`version`、`serialization`，无需修改。

## 使用示例

### 1. 定义 RPC 接口

```php
<?php
namespace App\Services;

use kuiper\rpc\attribute\RpcClient;

#[RpcClient(service: 'OrderService', ns: 'App\\Services', version: '1.0')]
interface OrderServiceInterface
{
    public function getOrder(string $orderId): Order;

    public function createOrder(CreateOrder $data): int;
}
```

### 2. 消费者注入

```php
<?php
namespace App\Controllers;

class OrderController
{
    public function __construct(
        private OrderServiceInterface $orderService
    ) {}

    public function get(string $orderId): Order
    {
        return $this->orderService->getOrder($orderId);
    }
}
```

### 3. 配置 endpoint

```php
// src/config.php
return [
    'application' => [
        'rpc' => [
            'default' => [
                'protocol' => 'http',
                'serialization' => 'jsonrpc',
                'host' => 'localhost',
                'port' => 8080,
                'path' => '/rpc',
            ],
            'services' => [
                [
                    'ns' => 'App\\Services',
                    'service' => 'OrderService',
                    'version' => '1.0',
                    'host' => 'order-service.prod.svc',
                    'port' => 8080,
                    'path' => '/api/v1/rpc',
                ],
            ],
        ],
    ],
];
```

## 边界情况处理

| 场景 | 处理方式 |
|------|---------|
| `#[RpcClient]` 在 `services` 数组中无匹配 | 使用 `default` 配置 |
| `default` 配置缺失 | 使用框架默认值 `localhost:8080/rpc` |
| `Serializer` 未注册 | 容器从 `SerializerConfiguration` 自动获取 |
| `ReflectionDocBlockFactory` 未注册 | 容器从 `ReflectionConfiguration` 自动获取 |
| 接口无 `#[RpcClient]` 属性 | 不注册，由用户手动创建 |
| `version` 匹配规则 | 空版本匹配所有；非空版本精确匹配 |

## 依赖关系

```
RpcClientConfiguration
  ← SerializerConfiguration (SerializerInterface)
  ← ReflectionConfiguration (ReflectionDocBlockFactoryInterface)
  ← DefaultRpcRequestHandler
  ← GuzzleHttpTransporter
  ← ProxyGenerator
  ← RpcExecutorFactory
  ← RpcRequestFactory (序列化 DTO)
  ← RpcExecutor (反序列化返回值)
```

## 文件变更清单

| 操作 | 文件 |
|------|------|
| 新建 | `src/rpc/RpcClientConfiguration.php` |
| 修改 | 无（`#[RpcClient]` 属性保持不变） |

## 实现注意事项

- **配置路径对齐**：使用 `application.rpc` 而非 `application.rpc_client`，与架构文档保持一致
- **配置结构对齐**：`default` + `services` 数组结构，与 `docs/ideas/rpc.md` §7.1 一致
- **服务匹配逻辑**：通过 `ns` + `service` + `version` 三元组匹配 `services` 数组条目
- **第一版仅支持 GuzzleHttpTransporter**：其他传输器（Socket/Swoole）后续扩展
- **不使用 TransporterFactory**：避免引入额外接口依赖
- **不修改现有 `#[RpcClient]` 属性**：元数据完整，现有代码兼容
- **Codec 自动注册**：`HttpJsonRpcCodec` 直接实例化，无需从容器获取
- **每个接口创建独立的 `RpcExecutorFactory`**：避免共享状态
