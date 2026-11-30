# RPC Client 端到端集成测试设计方案

**日期**: 2026-03-31
**目标**: 创建完整的 RPC Client 端到端集成测试，从接口方法调用到 Mock HTTP 响应的完整调用链验证

## 背景

当前 RPC Client 代码已有单元测试覆盖各组件：

- `RpcExecutorTest` — 测试 RpcExecutor 本身，mock 了 RequestHandler
- `GuzzleHttpTransporterTest` — 测试 GuzzleHttpTransporter，mock 了 ClientInterface
- `ProxyGeneratorTest` — 测试代理类生成
- `DefaultRpcRequestHandlerTest` — mock 了 TransporterInterface 和 CodecInterface

**缺失**：从接口 → 代理 → RpcExecutorFactory → DefaultRpcRequestHandler → GuzzleHttpTransporter 的端到端集成测试。

## 设计方案

### 调用链路

```
OrderServiceInterface (tests/rpc/fixtures/)
    ↓ ProxyGenerator 生成代理类
OrderServiceInterfaceProxy (运行时 eval)
    ↓ 调用方法
RpcExecutorFactory.createExecutor()
    ↓ 创建
RpcExecutor
    ↓ MiddlewareSupport (中间件栈)
DefaultRpcRequestHandler
    ↓ CodecRegistry 编解码
GuzzleHttpTransporter
    ↓ GuzzleHttp\ClientInterface (mock)
返回 JSON-RPC 2.0 响应
    ↓ HttpJsonRpcCodec 解析
返回结果
```

### 文件结构

```
tests/rpc/
    fixtures/
        Order.php                  # 订单模型
        CreateOrder.php            # 创建订单 DTO
        OrderServiceInterface.php  # RPC 客户端接口
    client/
        RpcClientIntegrationTest.php  # 集成测试类（新建）
```

### 详细设计

#### 1. Order.php — 订单模型

```php
<?php
declare(strict_types=1);

namespace kuiper\rpc\client\tests\fixtures;

class Order
{
    public function __construct(
        public readonly string $orderId,
        public readonly string $status,
        public readonly float $amount,
        public readonly \DateTimeImmutable $createdAt,
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            $data['order_id'],
            $data['status'],
            (float) $data['amount'],
            new \DateTimeImmutable($data['created_at']),
        );
    }
}
```

#### 2. CreateOrder.php — 创建订单 DTO

```php
<?php
declare(strict_types=1);

namespace kuiper\rpc\client\tests\fixtures;

class CreateOrder
{
    public function __construct(
        public readonly string $productId,
        public readonly int $quantity,
        public readonly float $price,
    ) {
    }

    public function toArray(): array
    {
        return [
            'product_id' => $this->productId,
            'quantity' => $this->quantity,
            'price' => $this->price,
        ];
    }
}
```

#### 3. OrderServiceInterface.php — RPC 客户端接口

```php
<?php
declare(strict_types=1);

namespace kuiper\rpc\client\tests\fixtures;

use kuiper\rpc\attribute\RpcClient;

#[RpcClient(service: 'OrderService', ns: 'App\\Services', version: '1.0')]
interface OrderServiceInterface
{
    public function getOrder(string $orderId): Order;
    public function createOrder(CreateOrder $data): int;
}
```

#### 4. RpcClientIntegrationTest.php — 集成测试

测试类继承 `kuiper\TestCase`（项目测试基类）。

**testGetOrderEndToEnd**: 验证从接口调用到 mock JSON-RPC 响应的完整流程。

```php
public function testGetOrderEndToEnd(): void
{
    // 1. Mock Guzzle ClientInterface
    $httpClient = $this->createMock(ClientInterface::class);
    $httpClient->method('send')->willReturn(new Response(200, [], json_encode([
        'jsonrpc' => '2.0',
        'result' => [
            'order_id' => 'ORD-001',
            'status' => 'completed',
            'amount' => 99.99,
            'created_at' => '2024-01-15T10:00:00+00:00',
        ],
        'id' => 1,
    ])));

    // 2. 构造完整调用链
    $transporter = new GuzzleHttpTransporter($httpClient);
    $handler = new DefaultRpcRequestHandler($transporter, new CodecRegistry());
    $executorFactory = new RpcExecutorFactory($handler, [], new RpcRequestFactory());
    $proxyGenerator = new ProxyGenerator($executorFactory);
    $generated = $proxyGenerator->generate(OrderServiceInterface::class);

    // 3. eval 代理类代码并实例化
    eval('?>' . $generated->getCode());
    $proxy = new $generated->getClassName()($executorFactory);
    $result = $proxy->getOrder('ORD-001');

    // 4. Assert
    $this->assertInstanceOf(Order::class, $result);
    $this->assertEquals('ORD-001', $result->orderId);
    $this->assertEquals('completed', $result->status);
    $this->assertEquals(99.99, $result->amount);
}
```

**testCreateOrderEndToEnd**: 验证带 DTO 参数的调用流程。

**testRpcErrorThrowsException**: 验证 RPC error 响应正确抛出异常。

### 设计决策

| 决策点 | 选择 | 理由 |
|--------|------|------|
| 模型类格式 | PHP 8 构造器属性提升 | 与项目现代风格一致 |
| 模型序列化 | 手动 fromArray/toArray | 不引入外部序列化库依赖 |
| 代理生成 | ProxyGenerator + eval() | 符合现有 ProxyGeneratorTest 模式 |
| Mock 层次 | Mock Guzzle ClientInterface | 真实网络路径 mock，覆盖 Codec 编解码 |
| 响应格式 | JSON-RPC 2.0 | 框架默认序列化格式 |
| Codec 注册 | new CodecRegistry() 默认 | 使用框架内置 HttpJsonRpcCodec |

### 依赖关系

- `tests/rpc/fixtures/Order.php` ← `OrderServiceInterface.php`
- `tests/rpc/fixtures/CreateOrder.php` ← `OrderServiceInterface.php`
- `tests/rpc/fixtures/OrderServiceInterface.php` ← `RpcClientIntegrationTest.php`
- `src/rpc/client/RpcExecutorFactory` ← 集成测试使用
- `src/rpc/client/ProxyGenerator` ← 集成测试使用
- `src/rpc/transporter/GuzzleHttpTransporter` ← 集成测试使用
- `src/rpc/client/DefaultRpcRequestHandler` ← 集成测试使用
- `src/rpc/codec/CodecRegistry` ← 集成测试使用
- `GuzzleHttp\ClientInterface` ← mock 依赖
