# RPC 模块

Kuiper RPC 模块提供声明式的 JSON-RPC 2.0 客户端与服务端能力，并通过独立的
Codec、Transporter、Middleware 和 Server 层与具体 HTTP 服务器解耦。

你可以把它理解为 Spring Boot 风格的 RPC 封装：

- 客户端：在接口上标注 `#[RpcClient]`，容器自动生成代理
- 服务端：在实现类上标注 `#[RpcService]`，或通过配置注册服务
- 传输：默认 HTTP + JSON-RPC，也支持 TCP JSON-RPC
- 运行环境：Slim、FrankenPHP、php-fpm、Swoole 等均可接入

## 特性

- ✅ **声明式客户端**：接口 + `#[RpcClient]`，无需手写 HTTP 调用
- ✅ **声明式服务端**：`#[RpcService]` 或配置注册
- ✅ **JSON-RPC 2.0**：标准错误码、请求 id、命名/位置参数
- ✅ **DTO 序列化**：请求参数自动 normalize，返回值按类型反序列化
- ✅ **分层架构**：Codec / Transporter / Middleware 均可替换
- ✅ **中间件**：重试、熔断、访问日志、服务发现等
- ✅ **连接池**：支持 TCP / Swoole 连接复用
- ✅ **TARS RPC 协议**：`TarsHttpJsonRpcCodec` 支持多返回值、out 参数（引用参数）与业务错误码
- ✅ **PSR-15 服务端**：可作为 FrankenPHP worker 或 Slim handler 运行

## 架构概览

```mermaid
flowchart LR
    subgraph Client
        P[Proxy] --> EF[RpcExecutorFactory]
        EF --> RE[RpcExecutor]
        RE --> MS[MiddlewareStack]
        MS --> H[DefaultRpcRequestHandler]
        H --> C[Codec]
        C --> T[Transporter]
    end
    T --> N[网络]
    subgraph Server
        N --> SH[JsonRpcHttpRequestHandler]
        SH --> S[RpcServer]
        S --> SC[Codec]
        SC --> RH[RpcServerRpcRequestHandler]
        RH --> R[ServiceRegistry]
        R --> SVC[Service 实例]
    end
```

## 快速开始

### 客户端

定义 RPC 接口：

```php
<?php
declare(strict_types=1);

namespace App\rpc;

use kuiper\rpc\attribute\RpcClient;

#[RpcClient(ns: 'demo', service: 'demo.DemoService', version: '1.0')]
interface DemoService
{
    public function hello(string $name): string;

    public function add(int $a, int $b): int;
}
```

在容器配置中注册客户端配置和组件扫描：

```php
<?php
// src/container.php
return [
    'component_scan' => [
        'App\\rpc',
    ],
    'configuration' => [
        \kuiper\rpc\RpcClientConfiguration::class,
    ],
];
```

配置服务端地址：

```php
<?php
// src/config.php
return [
    'application' => [
        'rpc' => [
            'default' => [
                'protocol' => 'http',
                'host' => '127.0.0.1',
                'port' => 8080,
                'path' => '/rpc',
            ],
        ],
    ],
];
```

注入并使用：

```php
class OrderService
{
    public function __construct(private readonly DemoService $demoService)
    {
    }

    public function run(): string
    {
        return $this->demoService->hello('Kuiper');
    }
}
```

### 服务端

实现服务：

```php
<?php
declare(strict_types=1);

namespace App\rpc;

use kuiper\rpc\attribute\RpcService;

#[RpcService(ns: 'demo', service: 'demo.DemoService', version: '1.0')]
class DemoServiceImpl
{
    public function hello(string $name): string
    {
        return 'Hello, '.$name.'!';
    }

    public function add(int $a, int $b): int
    {
        return $a + $b;
    }
}
```

容器配置：

```php
<?php
// src/container.php
return [
    'component_scan' => [
        'App\\rpc',
    ],
    'configuration' => [
        \kuiper\logger\LoggerConfiguration::class,
        \kuiper\rpc\RpcServerConfiguration::class,
    ],
];
```

PSR-15 入口（FrankenPHP / Slim）：

```php
<?php
// public/index.php
use kuiper\rpc\server\JsonRpcHttpApplication;
use Psr\Container\ContainerInterface;

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return function (ContainerInterface $container) {
    return $container->get(JsonRpcHttpApplication::class);
};
```

调用：

```bash
curl -sS -X POST http://127.0.0.1:8080/rpc \
  -H 'Content-Type: application/json' \
  -d '{"jsonrpc":"2.0","id":1,"method":"demo.DemoService.hello","params":{"name":"Kuiper"}}'
```

## 核心概念

| 概念 | 说明 |
|------|------|
| `#[RpcClient]` | 标注在接口上，容器自动生成客户端代理 |
| `#[RpcService]` | 标注在实现类上，`RpcServerConfiguration` 自动注册 |
| `ServiceLocator` | 服务标识：name + namespace + version |
| Codec | 请求/响应编解码，如 `HttpJsonRpcCodec` |
| Transporter | 网络传输，如 `GuzzleHttpTransporter` |
| Middleware | 客户端/服务端通用处理链 |
| `RpcServer` | 服务端编解码与请求处理编排 |
| `ServiceRegistry` | 服务实例注册表，按 locator 查找 |

## 文档导航

- [客户端](/modules/rpc/client)：声明式客户端、代理生成、DTO 序列化
- [服务端](/modules/rpc/server)：服务注册、PSR-15 接入、错误码
- [编解码](/modules/rpc/codec)：JSON-RPC、HTTP/TCP、v0.8 兼容
- [传输器](/modules/rpc/transporters)：HTTP、TCP、Swoole、连接池
- [中间件](/modules/rpc/middleware)：重试、熔断、日志、自定义中间件
- [服务发现](/modules/rpc/service-discovery)：服务解析与负载均衡
- [连接池](/modules/rpc/connection-pool)：连接复用、健康检查
- [Swoole 集成](/modules/rpc/swoole-integration)：Swoole 传输器与协程
- [配置参考](/modules/rpc/configuration)：完整配置项与环境变量
- [最佳实践](/modules/rpc/best-practices)：客户端配置、超时、中间件顺序、排查清单
- [测试](/modules/rpc/testing)：单元测试、集成测试、FrankenPHP 端到端

## 当前限制

- `RpcClientConfiguration` 目前只支持 `http` 协议；TCP 传输器需要手动构造。
- 客户端中间件通过 `application.rpc.*.middlewares` 配置（类名由容器解析），第一个元素在最外层；服务发现开启时 `ServiceDiscovery` 自动置顶。
- 客户端默认不设超时（沿用 Guzzle 默认），生产环境应显式配置 `timeout` / `connect_timeout`，否则下游无响应时调用方可能被无限挂住。
- 服务端提供 HTTP 接入（`JsonRpcHttpRequestHandler` / `JsonRpcHttpApplication`）；TCP 服务端监听器需要自行集成。
- `RpcServer` 当前只支持 JSON-RPC 序列化。

## 下一步

- 从 [客户端](/modules/rpc/client) 开始接入远程服务
- 或从 [服务端](/modules/rpc/server) 开始暴露 RPC 服务
