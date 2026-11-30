# RPC 框架架构设计

本文档描述 Kuiper RPC 框架的完整架构设计，面向框架开发者，用作后续实现工作的指导。

## 1. 架构概览

RPC 框架采用分层架构，从上到下分为四层：

```
┌─────────────────────────────────────────────────────────┐
│                     客户端调用层                          │
│         Proxy → RpcExecutorFactory → RpcExecutor       │
└─────────────────────────────────────────────────────────┘
                            ↓
┌─────────────────────────────────────────────────────────┐
│                    RPC 消息层                            │
│        RpcRequest / RpcResponse / RpcMethod              │
└─────────────────────────────────────────────────────────┘
                            ↓
┌─────────────────────────────────────────────────────────┐
│                    编解码层                               │
│  RequestCodecInterface / ResponseCodecInterface          │
│  (HttpJsonRpcCodec / TcpJsonRpcCodec)                   │
│  （由 Handler 内部调用）                                  │
└─────────────────────────────────────────────────────────┘
                            ↓
┌─────────────────────────────────────────────────────────┐
│                    传输层                                │
│         TransporterInterface (send TransportRequest)      │
│   HttpTransportRequest / TcpTransportRequest            │
└─────────────────────────────────────────────────────────┘
```

**核心设计原则：**
- RPC 消息层独立于传输层，不依赖 PSR-7 HTTP Message
- **protocol（传输协议）** — HTTP、TCP、Swoole 等底层网络通信方式
- **serialization（序列化方式）** — JSON-RPC、Hessian、Protobuf 等数据编解码格式
- Codec 负责 serialization 与传输层消息的相互转换，由 Handler 内部调用
- Transporter 负责底层的网络通信（protocol）
- Proxy 持有 `RpcExecutorFactory`，由 Factory 创建 `RpcExecutor` 执行调用
- 客户端 `DefaultRpcRequestHandler implements RequestHandlerInterface`，持有 Transporter 和 CodecRegistry，根据请求特征选择 Codec 进行编码/解码
- 服务端 `RpcServerRpcRequestHandler implements ServerRequestHandlerInterface`，持有 Service 注册表和 ResponseFactory，负责 Service 路由和方法调用

---

## 2. 传输层

传输层处理 **protocol（传输协议）**：HTTP、TCP、Swoole 等底层网络通信方式。

### 2.1 TransporterInterface

传输层接口，负责发送 `TransportRequestInterface` 并返回 `TransportResponseInterface`。

```mermaid
classDiagram
    class TransporterInterface {
        <<interface>>
        +send(TransportRequestInterface): TransportResponseInterface
        +close(): void
    }
    TransporterInterface <|.. SocketTcpTransporter
    TransporterInterface <|.. SwooleTcpTransporter
    TransporterInterface <|.. GuzzleHttpTransporter
```

- `SocketTcpTransporter` — 同步 TCP Socket
- `SwooleTcpTransporter` — Swoole 同步 TCP
- `SwooleCoroutineTcpTransporter` — Swoole 协程 TCP
- `GuzzleHttpTransporter` — 基于 Guzzle 的 HTTP 传输

#### 2.1.1 超时配置

超时配置通过 `Endpoint` 传递，Transporter 在发起请求时从 Endpoint 读取：

- `connectTimeout` — 建立 TCP 连接或 HTTP 连接的超时时间
- `receiveTimeout` — 等待响应的超时时间

```php
$endpoint = new Endpoint(
    protocol: 'http',
    host: '127.0.0.1',
    port: 8080,
    connectTimeout: 1.0,   // 1 秒连接超时
    receiveTimeout: 5.0,   // 5 秒读取超时
    options: ['pool_size' => 10]
);
```

各 Transporter 实现负责将这两个超时参数应用到底层网络调用（如 `fsockopen`、`curl_setopt`）。

### 2.2 TransportRequestInterface / TransportResponseInterface

传输层消息接口，抽象 HTTP 和 TCP 两种传输协议（protocol）的统一消息格式。

```mermaid
classDiagram
    class TransportRequestInterface {
        <<interface>>
        +getContent(): string
        +getMetadata(): array
    }
    class TransportResponseInterface {
        <<interface>>
        +getContent(): string
        +getMetadata(): array
    }

    HttpTransportRequest ..|> TransportRequestInterface
    HttpTransportResponse ..|> TransportResponseInterface
    TcpTransportRequest ..|> TransportRequestInterface
    TcpTransportResponse ..|> TransportResponseInterface
```

**HTTP 实现：** 包装 PSR-7 Message，metadata 为 HTTP headers
**TCP 实现：** 包装原始 JSON 字符串，metadata 为空或自定义 header

---

## 3. 编解码层

### 3.1 编解码器接口

Codec 负责 RPC 消息层与传输层消息之间的相互转换：
- **Request 方向**：`RpcRequest` → `TransportRequest`，以及 `TransportRequest` → `RpcRequest`
- **Response 方向**：`RpcResponse` → `TransportResponse`，以及 `TransportResponse` → `RpcResponse`

编解码按 **serialization（序列化方式）** 区分，如 `HttpJsonRpcCodec`、`TcpJsonRpcCodec`。

由于请求和响应的编解码操作相互独立，接口拆分为两个：

```mermaid
classDiagram
    class RequestCodecInterface {
        <<interface>>
        +supports(string $protocol, string $serialization): bool
        +encodeRequest(RpcRequestInterface): TransportRequestInterface
        +decodeRequest(TransportRequestInterface): RpcRequestInterface
    }

    class ResponseCodecInterface {
        <<interface>>
        +supports(string $protocol, string $serialization): bool
        +encodeResponse(RpcResponseInterface): TransportResponseInterface
        +decodeResponse(TransportResponseInterface, ?RpcRequestInterface): RpcResponseInterface
    }

    class CodecInterface {
        <<interface>>
        +supports(string $protocol, string $serialization): bool
        +encodeRequest(RpcRequestInterface): TransportRequestInterface
        +decodeRequest(TransportRequestInterface): RpcRequestInterface
        +encodeResponse(RpcResponseInterface): TransportResponseInterface
        +decodeResponse(TransportResponseInterface, ?RpcRequestInterface): RpcResponseInterface
    }

    CodecInterface --|> RequestCodecInterface
    CodecInterface --|> ResponseCodecInterface
```

**职责分离：**
- Codec 只负责 RPC 协议层编码，不处理 HTTP headers
- 传输层细节由 Transporter 处理
- 传输层错误（HTTP 4xx/5xx）由 Transporter 抛出异常

### 3.2 AbstractJsonRpcCodec

JSON-RPC 编解码的抽象基类，共享 JSON-RPC 协议的数据构建和解析逻辑。

```mermaid
classDiagram
    class AbstractJsonRpcCodec {
        <<abstract>>
        +supports(string $protocol, string $serialization): bool
        +encodeRequest(RpcRequestInterface): TransportRequestInterface
        +decodeRequest(TransportRequestInterface): RpcRequestInterface
        +decodeResponse(TransportResponseInterface, ?RpcRequestInterface): RpcResponseInterface
        #buildJsonRpcData(RpcRequestInterface): array
        #parseJsonRpcRequest(array): RpcRequestInterface
        #parseJsonRpcResponse(array): RpcResponseInterface
        #createTransportRequest(string): TransportRequestInterface
    }

    class HttpJsonRpcCodec {
        +supports('http', 'jsonrpc'): bool
        +encodeRequest(RpcRequestInterface): TransportRequestInterface
        +encodeResponse(RpcResponseInterface): TransportResponseInterface
        +decodeRequest(TransportRequestInterface): RpcRequestInterface
        #createTransportRequest(string): TransportRequestInterface
    }

    class TcpJsonRpcCodec {
        +supports('tcp', 'jsonrpc'): bool
        +encodeResponse(RpcResponseInterface): TransportResponseInterface
        +decodeRequest(TransportRequestInterface): RpcRequestInterface
        #createTransportRequest(string): TransportRequestInterface
    }

    AbstractJsonRpcCodec <|-- HttpJsonRpcCodec
    AbstractJsonRpcCodec <|-- TcpJsonRpcCodec
```

**两个子类的差异：**
- `HttpJsonRpcCodec::encodeRequest()` 使用请求的 Endpoint 构建 URI
- `TcpJsonRpcCodec::encodeRequest()` 通过父类模板方法使用 `createTransportRequest` 工厂
- `HttpJsonRpcCodec::encodeResponse()` 返回 200 状态码的 `HttpTransportResponse`
- `TcpJsonRpcCodec::encodeResponse()` 返回纯 JSON 字符串的 `TcpTransportResponse`

### 3.3 CodecRegistry

Codec 注册表，通过 `supports()` 方法查找匹配的 Codec。

```mermaid
classDiagram
    class CodecRegistry {
        +register(CodecInterface $codec): self
        +get(string $protocol, string $serialization): ?CodecInterface
        +getRequestCodec(string $protocol, string $serialization): ?RequestCodecInterface
        +getResponseCodec(string $protocol, string $serialization): ?ResponseCodecInterface
    }
    CodecRegistry o-- "0..*" RequestCodecInterface&ResponseCodecInterface
```

- `DefaultRpcRequestHandler` 使用 `getRequestCodec()` 获取请求编解码器
- `RpcServer` 使用 `getRequestCodec()` 获取请求解码器，用 `encodeResponse()` 编码响应


---

## 4. RPC 消息层

### 4.1 核心接口

RPC 消息层独立于 PSR-7，专注于 RPC 场景的核心方法。

```mermaid
classDiagram
    class RpcRequestInterface {
        <<interface>>
        +getRpcMethod(): RpcMethodInterface
        +withRpcMethod(RpcMethodInterface): static
        +getEndpoint(): ?Endpoint
        +withEndpoint(Endpoint): static
        +getServiceLocator(): ServiceLocatorInterface
        +getAttributes(): array
        +getAttribute(string $name, mixed $default): mixed
        +withAttribute(string $name, mixed $value): static
    }

    class RpcResponseInterface {
        <<interface>>
        +getRequest(): RpcRequestInterface
        +getResult(): array
        +withResult(array $result): static
        +getError(): ?Throwable
        +withError(Throwable $error): static
    }

    class RpcServerRequestInterface {
        <<interface>>
        +getRpcMethod(): RpcMethodInterface
        +getServiceLocator(): ServiceLocatorInterface
    }
```

**设计决策：**
- 完全移除 PSR-7 依赖，不保留 `getHttpRequest()/getHttpResponse()` 方法
- 使用 `withXxx()` 不可变方法模式

### 4.2 RpcMethodInterface

持有 RPC 方法的元信息。

```mermaid
classDiagram
    class RpcMethodInterface {
        <<interface>>
        +getTarget(): object|string
        +getTargetClass(): string
        +getServiceLocator(): ServiceLocatorInterface
        +getMethodName(): string
        +getArguments(): array
        +withArguments(array $args): static
        +getResult(): array
        +withResult(array $result): static
    }
```

### 4.3 RpcContext

`RpcContext` 是一个工具类，用于从 `RpcRequest.getAttributes()` 中提取 RPC 上下文信息，本身不持有数据。

```mermaid
classDiagram
    class RpcContext {
        <<final class>>
        +TRACE_ID: "rpc.trace_id"
        +SPAN_ID: "rpc.span_id"
        +fromAttributes(array): RpcContext
        +withTrace(array, traceId, ?spanId): array
        +getTraceId(): ?string
        +getSpanId(): ?string
    }
```

**设计要点：**
- `RpcRequest.getAttributes()` 是唯一的上下文存储，`RpcContext` 不作为独立接口
- trace 信息以约定 key（`rpc.trace_id`、`rpc.span_id`）存储在 attributes 中
- 中间件通过 `RpcContext::withTrace($attrs, $traceId, $spanId)` 写入 trace 信息
- 业务代码通过 `RpcContext::fromAttributes($request->getAttributes())->getTraceId()` 读取
- `ServiceLocatorInterface` 标识服务身份（ns + service + version），不持有 Endpoint

```mermaid
classDiagram
    class ServiceLocatorInterface {
        <<interface>>
        +getName(): string
        +getNamespace(): string
        +getVersion(): string
        +equals(ServiceLocatorInterface): bool
    }

    class Endpoint {
        -protocol: string  "传输协议：http、tcp、swoole"
        -host: string
        -port: int
        -connectTimeout: ?float
        -receiveTimeout: ?float
        -options: array
    }

    class RpcClient {
        <<attribute>>
        ns: string
        service: string
        version: string
        serialization: string "数据序列化方式：jsonrpc、hessian"
    }
```

---

## 5. 客户端

### 5.1 客户端实体关系

```mermaid
classDiagram
    class Proxy {
        -rpcExecutorFactory: RpcExecutorFactoryInterface
        +__call(string $method, array $args): mixed
    }

    class ProxyGeneratorInterface {
        <<interface>>
        +generate(string $interfaceName, array $context): GeneratedClass
    }

    class ProxyGenerator {
        +generate(string $interfaceName, array $context): GeneratedClass
    }

    class RpcExecutorFactoryInterface {
        <<interface>>
        +createExecutor(object $proxy, string $method, array $args): RpcExecutorInterface
    }

    class RpcRequestFactoryInterface {
        <<interface>>
        +createRequest(object $proxy, string $method, array $args): RpcRequestInterface
    }

    class RpcExecutor {
        -rpcRequestHandler: RequestHandlerInterface
        -rpcRequest: RpcRequestInterface
        -middlewares: MiddlewareInterface[]
        +execute(): mixed
    }

    class RpcExecutorInterface {
        <<interface>>
        +execute(): mixed
    }

    class RequestHandlerInterface {
        <<interface>>
        +handle(RpcRequestInterface): RpcResponseInterface
    }

    class DefaultRpcRequestHandler {
        -transporter: TransporterInterface
        -codec: CodecInterface
        +handle(RpcRequestInterface): RpcResponseInterface
    }

    class RpcClient {
        <<attribute>>
        ns: string
        service: string
        version: string
    }

    ProxyGenerator ..|> ProxyGeneratorInterface
    Proxy *-- RpcExecutorFactoryInterface
    Proxy .. "annotated by" RpcClient
    RpcExecutorFactory ..|> RpcExecutorFactoryInterface
    RpcExecutorFactory ..> RpcRequestFactoryInterface
    RpcExecutorFactoryInterface ..> RpcExecutor
    RpcExecutor ..|> RpcExecutorInterface
    RpcExecutor ..> RequestHandlerInterface
    DefaultRpcRequestHandler ..|> RequestHandlerInterface
    DefaultRpcRequestHandler ..> TransporterInterface
    DefaultRpcRequestHandler ..> CodecInterface
```

**调用流程：**

```mermaid
sequenceDiagram
    participant C as 客户端
    participant P as Proxy
    participant F as RpcExecutorFactory
    participant RF as RpcRequestFactory
    participant E as RpcExecutor
    participant H as DefaultRpcRequestHandler
    participant Co as Codec
    participant T as Transporter
    participant N as Network

    C->>P: 调用方法
    P->>F: createExecutor($this, $method, $args)
    F->>RF: createRequest($proxy, $method, $args)
    RF-->>F: RpcRequest
    F->>E: new RpcExecutor(rpcRequest)
    E->>E: MiddlewareStack.handle(request)
    E->>H: handle(rpcRequest)
    H->>Co: Codec.encodeRequest(RpcRequest)
    Co-->>H: TransportRequest
    H->>T: Transporter.send(TransportRequest)
    T->>N: HTTP/TCP 请求
    N-->>T: HTTP/TCP 响应
    T-->>H: TransportResponse
    H->>Co: Codec.decodeResponse(TransportResponse)
    Co-->>H: RpcResponse
    H-->>E: RpcResponse
    E-->>P: result
    P-->>C: 返回调用结果
```

**说明：**
- `DefaultRpcRequestHandler implements RequestHandlerInterface`，持有 `Transporter` 和 `CodecRegistry`，根据请求特征选择 Codec 进行编码/解码
- `RpcExecutor` 持有预构建的 `RpcRequest`，由 `MiddlewareStack` 包裹后委托给 `DefaultRpcRequestHandler` 处理

### 5.2 客户端配置

使用 PHP 8 Attribute 定义服务客户端：

```php
#[RpcClient(ns: 'default', service: 'order.OrderService', version: '2.1.0', serialization: 'jsonrpc')]
interface OrderService
{
    public function createOrder(array $items): Order;
}
```

接口上的 `@RpcClient` 注解提供服务的 namespace、service name、version 和 serialization，框架根据这些信息解析对应的 Transporter 和 Codec。ProxyGenerator 从该接口生成代理类，代理持有 `RpcExecutorFactory`。

**设计要点：**
- Proxy 由 `ProxyGenerator` 从服务接口生成，持有 `RpcExecutorFactory`
- Transporter 不在 Proxy 构造参数中指定，而是通过接口上的 `@RpcClient` 注解声明，由 `RpcExecutorFactory` 解析
- Proxy 使用 `__call` 魔术方法委托给 `RpcExecutorFactory.createExecutor()` 创建的 `RpcExecutor`
- `RpcExecutor` 持有 `RpcRequestHandler`（包含 Transporter）和 `MiddlewareStack`

---

## 6. 服务端

### 6.1 服务端实体关系

```mermaid
classDiagram
    class RpcServer {
        -requestHandler: ServerRequestHandlerInterface
        -codecRegistry: CodecRegistry
        +handle(TransportRequestInterface): TransportResponseInterface
    }

    class ServerRequestHandlerInterface {
        <<interface>>
        +handle(RpcRequestInterface): RpcResponseInterface
    }

    class RpcServerRpcRequestHandler {
        -services: Service[]
        -responseFactory: RpcServerResponseFactoryInterface
        -middlewares: MiddlewareInterface[]
        +handle(RpcRequestInterface): RpcResponseInterface
        +serve(RpcRequestInterface): RpcResponseInterface
    }

    class RpcServerResponseFactoryInterface {
        <<interface>>
        +createResponse(RpcRequestInterface): RpcResponseInterface
        +createErrorResponse(RpcRequestInterface, Throwable): RpcResponseInterface
    }

    class Service {
        -serviceLocator: ServiceLocatorInterface
        -serviceInstance: object
    }

    class ServiceRegistryInterface {
        <<interface>>
        +register(Service $service): void
        +deregister(Service $service): void
    }

    RpcServer ..> CodecRegistry
    RpcServer ..> ServerRequestHandlerInterface
    RpcServerRpcRequestHandler ..|> ServerRequestHandlerInterface
    RpcServerRpcRequestHandler o-- Service
    RpcServerRpcRequestHandler ..> RpcServerResponseFactoryInterface
    RpcServerRpcRequestHandler ..> MiddlewareSupport
```

**RpcServer 职责：** 从传输层接收 `TransportRequest`，通过 `CodecRegistry` 选择合适的 Codec 解码为 `RpcRequest`，然后委托 `RpcServerRpcRequestHandler` 处理。响应时将 `RpcResponse` 编码为 `TransportResponse` 返回。

### 6.2 请求处理流程

```mermaid
sequenceDiagram
    participant N as Network
    participant S as RpcServer
    participant Co as Codec
    participant H as RpcServerRpcRequestHandler
    participant M as MiddlewareStack
    participant Svc as Service
    participant I as ServiceImpl

    N->>S: TransportRequest
    S->>Co: Codec.decodeRequest(TransportRequest)
    Co-->>S: RpcRequest
    S->>H: handle(RpcRequest)
    H->>M: apply middlewares
    M->>H: serve(request)
    H->>Svc: 获取 Service
    Svc-->>H: serviceInstance
    H->>I: 调用方法($args)
    I-->>H: result
    H-->>M: RpcResponse
    M-->>H: RpcResponse
    H-->>S: RpcResponse
    S->>Co: Codec.encodeResponse(RpcResponse)
    Co-->>S: TransportResponse
    S-->>N: TransportResponse
```

### 6.3 服务路由匹配

`RpcServerRpcRequestHandler` 内部通过 `ServiceRegistry` 根据 `RpcRequest` 解析对应的 `Service` 实例：

1. **Service 注册** — 应用启动时，通过 `@RpcService` 注解或配置将服务实现类注册到 `ServiceRegistry`，以 `ServiceLocator`（ns + service + version）为 key 存储
2. **请求匹配** — `RpcServerRpcRequestHandler.serve()` 从 `RpcRequest` 中提取 `ServiceLocator`，在 `ServiceRegistry` 中查找匹配的 `Service`
3. **方法调用** — 通过 `RpcMethodInterface.getMethodName()` 反射调用 `Service` 实例上的对应方法

```
RpcRequest
  ├─ getRpcMethod().getServiceLocator() → ns: "default", service: "order.OrderService", version: "2.1.0"
  ├─ getRpcMethod().getMethodName()   → "createOrder"
  └─ getRpcMethod().getArguments()    → [items: [...]]
                                        ↓
                              ServiceRegistry.lookup(ServiceLocator)
                                        ↓
                              Service { serviceLocator, serviceInstance }
                                        ↓
                              反射调用 $serviceInstance->createOrder($items)
```

**多版本共存：** 同一 `service` 名可注册多个不同 `version` 的实例，通过 `ServiceLocator` 精确匹配。

---

## 7. 配置示例

### 7.1 元信息配置

参考 Dubbo 3.0 + Triple 协议的服务元信息模型：

```php
[
    'application' => [
        'rpc' => [
            'default' => [
                'protocol' => 'http',
                'serialization' => 'jsonrpc'
            ],
            'services' => [
                    [
                        'ns' => 'order', 
                        'service' => 'order.OrderService',
                        'version' => '2.1.0',
                    ]
                ]
            ]
        ]
    ]
]
```

### 7.2 Service Stub

```php
#[RpcClient(ns: 'order', service: 'order.OrderService', version: '2.1.0', serialization: 'jsonrpc')]
interface OrderService
{
    public function createOrder(array $items): Order;
}
```

**说明：** `@RpcClient` 注解声明服务的元信息（ns、service、version、serialization），用于 `RpcExecutorFactory` 解析 Transporter 和 Codec。ProxyGenerator 从该接口生成代理类。

---

## 8. 中间件

### 8.1 设计模式

RPC 中间件采用与 Web 中间件相同的模式：`process(Request, Handler)` 方法，先执行业务逻辑再调用下一个处理器。

**与 HTTP 中间件对比：**

| 方面 | HTTP 中间件 | RPC 中间件 |
|------|------------|-----------|
| 请求类型 | `ServerRequestInterface` | `RpcRequestInterface` |
| 响应类型 | `ResponseInterface` | `RpcResponseInterface` |
| 处理器 | `RequestHandlerInterface` | `RequestHandlerInterface` |
| 工厂 | `MiddlewareFactory` | `MiddlewareFactoryInterface` |
| 优先级 | `getPriority()` | `getPriority()` |

### 8.2 MiddlewareInterface

```mermaid
classDiagram
    class MiddlewareInterface {
        <<interface>>
        +process(RpcRequestInterface, RequestHandlerInterface): RpcResponseInterface
    }

    class DelegateRequestHandler {
        <<internal>>
        -delegation: callable
        +handle(RpcRequestInterface): RpcResponseInterface
    }

    class MiddlewareStack {
        -middlewares: MiddlewareInterface[]
        -final: RequestHandlerInterface
        +handle(RpcRequestInterface): RpcResponseInterface
        +withFinalHandler(RequestHandlerInterface): self
    }

    class MiddlewareFactoryInterface {
        <<interface>>
        +getPriority(): int
        +create(ContainerInterface): MiddlewareInterface
    }

    MiddlewareInterface <|.. CircuitBreakerMiddleware
    MiddlewareInterface <|.. RetryMiddleware
    MiddlewareInterface <|.. ServiceDiscoveryMiddleware
    MiddlewareInterface <|.. NormalizeArgumentsMiddleware
    MiddlewareInterface <|.. NamespaceAsHostMiddleware
    MiddlewareInterface <|.. AddRequestRefererMiddleware

    MiddlewareStack o-- MiddlewareInterface
    MiddlewareStack ..> DelegateRequestHandler
    DelegateRequestHandler ..|> RequestHandlerInterface
```

### 8.3 MiddlewareStack 执行流程

```mermaid
sequenceDiagram
    participant C as Client
    participant S as MiddlewareStack
    participant M1 as Middleware 1
    participant M2 as Middleware 2
    participant F as FinalHandler

    C->>S: handle(RpcRequest)
    S->>M1: process(request, handler2)
    M1->>M2: process(request, handler3)
    M2->>F: handle(request)
    F-->>M2: RpcResponse
    M2-->>M1: RpcResponse
    M1-->>S: RpcResponse
    S-->>C: RpcResponse
```

### 8.4 内置中间件

#### CircuitBreakerMiddleware

断路器中间件，基于 `CircuitBreakerFactory` 实现。

```php
class CircuitBreaker implements MiddlewareInterface
{
    public function __construct(private readonly CircuitBreakerFactory $circuitBreakerFactory)
    {
    }

    public function process(RpcRequestInterface $request, RequestHandlerInterface $handler): RpcResponseInterface
    {
        return $this->circuitBreakerFactory
            ->create($request->getRpcMethod()->getServiceLocator()->getName())
            ->call([$handler, 'handle'], $request);
    }
```

> **注：** 客户端中间件（如 CircuitBreaker、Retry）的 `process()` 方法接收 `RequestHandlerInterface`，确保仅在客户端有效。
```

**配置：**（所有字段均有默认值，可只覆盖需要定制的字段）

| 字段 | 默认值 | 说明 |
|------|--------|------|
| `failure_rate_threshold` | 50 | 触发断路的失败率阈值（%） |
| `slow_call_rate_threshold` | 80 | 慢调用率阈值（%） |
| `slow_call_duration_threshold` | `'2s'` | 慢调用判定阈值 |
| `minimum_number_of_calls` | 10 | 熔断前最小采样数 |
| `sliding_window_size` | 100 | 滑动窗口大小 |
| `ignore_exceptions` | `[]` | 忽略的异常类（不计入失败） |

#### RetryMiddleware

重试中间件，基于 `RetryFactory` 实现。

```php
class Retry implements MiddlewareInterface
{
    public function __construct(private readonly RetryFactory $retryFactory)
    {
    }

    public function process(RpcRequestInterface $request, RequestHandlerInterface $handler): RpcResponseInterface
    {
        $method = $request->getRpcMethod();
        return $this->retryFactory
            ->create($method->getServiceLocator()->getName().'::'.$method->getMethodName())
            ->call([$handler, 'handle'], $request);
    }
}
```

**配置：**

```php
[
    'application' => [
        'client' => [
            'retry' => [
                'default' => [
                    'max_attempts' => 3,
                    'wait_duration' => '100ms',
                    'retry_on_exceptions' => [CommunicationException::class],
                    'ignore_exceptions' => [ServerException::class, InvalidArgumentException::class],
                ],
            ],
        ],
    ],
]
```

**配置：**（`max_attempts` 为必填，其余有默认值）

| 字段 | 默认值 | 说明 |
|------|--------|------|
| `max_attempts` | **必填** | 最大重试次数（含原请求） |
| `wait_duration` | `'100ms'` | 重试间隔 |
| `retry_on_exceptions` | `[CommunicationException::class]` | 可重试的异常类 |
| `ignore_exceptions` | `[ServerException::class]` | 忽略的异常类（直接抛出） |

#### ServiceDiscoveryMiddleware

服务发现中间件，根据 `ServiceLocator` 解析服务地址并选择负载均衡节点。解析出的 `Endpoint` 通过 `RpcRequest.withEndpoint()` 写入请求，后续中间件（如 AccessLogMiddleware）可直接通过 `RpcRequest.getEndpoint()` 获取目标地址。

```mermaid
classDiagram
    class ServiceDiscovery {
        -serviceResolver: ServiceResolverInterface
        -cache: CacheInterface
        -loadBalance: LoadBalanceAlgorithm
        +process(RpcRequestInterface, RequestHandlerInterface): RpcResponseInterface
        +resolve(ServiceLocatorInterface): Endpoint
        +removeAddress(ServiceLocatorInterface, string): void
    }

    class ServiceResolverInterface {
        &lt;&lt;interface&gt;&gt;
        +resolve(ServiceLocatorInterface): ?ServiceEndpoint
    }

    class LoadBalanceAlgorithm {
        &lt;&lt;enum&gt;&gt;
        ROUND_ROBIN
        RANDOM
        EQUALITY
    }

    ServiceDiscovery --> ServiceResolverInterface
    ServiceDiscovery --> CacheInterface
```

#### NormalizeArgumentsMiddleware

参数标准化中间件，使用 `NormalizerInterface` 将方法参数标准化后传递给下游。

#### NamespaceAsHostMiddleware

将 `ServiceLocator` 的 namespace 作为请求的 host，便于服务发现。

#### AddRequestRefererMiddleware

在请求 header 中添加调用方信息（referer）。中间件从 `RpcRequest.getAttributes()` 中读取 trace 信息，写入 HTTP headers 或 TCP header。

### 8.5 中间件工厂

与 HTTP 中间件一致，通过 `MiddlewareFactoryInterface` 创建中间件实例：

```php
abstract class AbstractMiddlewareFactory implements MiddlewareFactoryInterface
{
    public function __construct(private readonly int $priority = 1024)
    {
    }

    public function getPriority(): int
    {
        return $this->priority;
    }
}
```

中间件执行顺序由 DI 容器根据 `getPriority()` 排序（数值小的先执行），`MiddlewareStack` 按容器注入的数组顺序依次调用各中间件的 `process()` 方法。

### 8.6 中间件与 Codec 的关系

```
客户端调用 → [Middleware 1] → [Middleware 2] → RpcExecutor
                                                    ↓
                                              DefaultRpcRequestHandler.handle()
                                                    ↓
                                              Codec.encode() ← Handler 内部调用
                                                    ↓
                                              Transporter.send()
                                                    ↓
                                              TransportResponse
                                                    ↓
                                              Codec.decode() ← Handler 内部调用
                                                    ↓
                                              RpcResponse ← [Middleware 2] ← [Middleware 1]
```

中间件作用于 RPC 消息层（感知 `RpcRequest`/`RpcResponse`），不感知传输层细节。Codec 在 `DefaultRpcRequestHandler` 内部被调用，对中间件不可见。

---

## 9. 扩展机制

### 9.1 HTTP Headers 透传

通过 `X-Rpc-` 前缀的 HTTP Header 传递 RPC 扩展信息：

- `X-Rpc-Ns` — namespace
- `X-Rpc-Service` — 服务名
- `X-Rpc-Version` — 版本
- `X-Rpc-Trace-Id` — trace ID
- `X-Rpc-Span-Id` — span ID

### 9.2 TCP Header 包装

TCP 协议下，通过 JSON 对象包装传递元信息：

```json
{
    "meta": {
        "traceId": "abc123",
        "ns": "default"
    },
    "data": { /* JSON-RPC 请求体 */ }
}
```

### 9.3 OpenTelemetry 集成

支持 W3C traceparent 标准的 trace 传播：

```
traceparent: 00-<trace-id>-<span-id>-01
```

---

## 10. 文件结构

```
src/rpc/
├── codec/
│   ├── CodecInterface.php
│   ├── RequestCodecInterface.php
│   ├── ResponseCodecInterface.php
│   ├── AbstractJsonRpcCodec.php
│   ├── HttpJsonRpcCodec.php
│   ├── TcpJsonRpcCodec.php
│   └── CodecRegistry.php
├── transporter/
│   ├── TransporterInterface.php
│   ├── PooledTransporter.php
│   ├── TransporterFactoryInterface.php
│   ├── Closable.php
│   ├── Endpoint.php
│   └── message/
│       ├── TransportRequestInterface.php
│       ├── TransportResponseInterface.php
│       ├── HttpTransportRequest.php
│       ├── HttpTransportResponse.php
│       ├── TcpTransportRequest.php
│       └── TcpTransportResponse.php
├── message/
│   ├── RpcRequestInterface.php
│   ├── RpcResponseInterface.php
│   ├── RpcServerRequestInterface.php
│   ├── RpcMethodInterface.php
│   └── ServiceLocatorInterface.php
├── client/
│   ├── DefaultRpcRequestHandler.php
│   ├── RpcExecutor.php
│   ├── RpcExecutorInterface.php
│   ├── RpcExecutorFactory.php
│   ├── RpcExecutorFactoryInterface.php
│   ├── RpcRequestFactoryInterface.php
│   ├── ProxyGenerator.php
│   ├── ProxyGeneratorInterface.php
│   ├── RequestHandlerInterface.php
│   ├── ServerRequestHandlerInterface.php
│   ├── RpcResponseFactoryInterface.php
│   ├── RpcResponseNormalizer.php
│   └── middleware/
│       ├── CircuitBreaker.php
│       ├── Retry.php
│       ├── ServiceDiscovery.php
│       ├── NormalizeArguments.php
│       ├── NamespaceAsHost.php
│       └── AddRequestReferer.php
├── middleware/
│   ├── MiddlewareInterface.php
│   ├── MiddlewareFactoryInterface.php
│   ├── MiddlewareStack.php
│   ├── DelegateRequestHandler.php
│   ├── MiddlewareSupport.php
│   └── AbstractMiddlewareFactory.php
├── server/
│   ├── RpcServer.php
│   ├── RpcServerRpcRequestHandler.php
│   ├── RpcServerResponseFactoryInterface.php
│   ├── Service.php
│   └── ServiceRegistryInterface.php
└── attribute/
    └── RpcClient.php
```
