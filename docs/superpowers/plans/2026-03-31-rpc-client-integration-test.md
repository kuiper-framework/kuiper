# RPC Client 端到端集成测试实现计划

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** 创建完整的 RPC Client 端到端集成测试，从 `OrderServiceInterface` 接口方法调用到 Mock HTTP 响应的完整调用链验证

**Architecture:** 通过 Mock `GuzzleHttp\ClientInterface` 返回 JSON-RPC 2.0 响应，覆盖 ProxyGenerator → RpcExecutorFactory → DefaultRpcRequestHandler → GuzzleHttpTransporter → CodecRegistry 的完整链路。测试文件放在 `tests/rpc/fixtures/` 和 `tests/rpc/client/` 下。

**Tech Stack:** PHPUnit, GuzzleHttp, kuiper\rpc\*

---

## 文件清单

| 操作 | 文件路径 |
|------|---------|
| 新建 | `tests/rpc/fixtures/Order.php` |
| 新建 | `tests/rpc/fixtures/CreateOrder.php` |
| 新建 | `tests/rpc/fixtures/OrderServiceInterface.php` |
| 新建 | `tests/rpc/client/RpcClientIntegrationTest.php` |

---

## 任务列表

### Task 1: 创建 Order 订单模型

**Files:**
- Create: `tests/rpc/fixtures/Order.php`

- [ ] **Step 1: 创建 tests/rpc/fixtures/ 目录**

```bash
mkdir -p tests/rpc/fixtures
```

- [ ] **Step 2: 创建 Order.php**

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

- [ ] **Step 3: 验证文件语法正确**

```bash
php -l tests/rpc/fixtures/Order.php
```

- [ ] **Step 4: 提交**

```bash
git add tests/rpc/fixtures/Order.php
git commit -m "test(fixtures): add Order model for RPC integration test"
```

---

### Task 2: 创建 CreateOrder DTO

**Files:**
- Create: `tests/rpc/fixtures/CreateOrder.php`

- [ ] **Step 1: 创建 CreateOrder.php**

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

- [ ] **Step 2: 验证文件语法正确**

```bash
php -l tests/rpc/fixtures/CreateOrder.php
```

- [ ] **Step 3: 提交**

```bash
git add tests/rpc/fixtures/CreateOrder.php
git commit -m "test(fixtures): add CreateOrder DTO for RPC integration test"
```

---

### Task 3: 创建 OrderServiceInterface 接口

**Files:**
- Create: `tests/rpc/fixtures/OrderServiceInterface.php`

- [ ] **Step 1: 创建 OrderServiceInterface.php**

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

- [ ] **Step 2: 验证文件语法正确**

```bash
php -l tests/rpc/fixtures/OrderServiceInterface.php
```

- [ ] **Step 3: 提交**

```bash
git add tests/rpc/fixtures/OrderServiceInterface.php
git commit -m "test(fixtures): add OrderServiceInterface for RPC integration test"
```

---

### Task 4: 创建 RpcClientIntegrationTest 集成测试

**Files:**
- Create: `tests/rpc/client/RpcClientIntegrationTest.php`

**注意：** `CodecRegistry` 默认不含任何 codec，必须显式注册 `HttpJsonRpcCodec`：
```php
new CodecRegistry([new HttpJsonRpcCodec()])
```

**注意：** `RpcResponse` 构造函数期望 `$result` 为 `array`。`parseJsonRpcResponse` 中 `$data['result'] ?? []` 如果 result 是 scalar（如 `12345`）会导致 TypeError。因此 mock 响应中 `result` 字段必须为数组格式。

- [ ] **Step 1: 创建测试文件骨架**

```php
<?php

declare(strict_types=1);

namespace kuiper\rpc\client\tests;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Response;
use kuiper\rpc\client\DefaultRpcRequestHandler;
use kuiper\rpc\client\ProxyGenerator;
use kuiper\rpc\client\RpcExecutorFactory;
use kuiper\rpc\client\RpcRequestFactory;
use kuiper\rpc\codec\CodecRegistry;
use kuiper\rpc\codec\HttpJsonRpcCodec;
use kuiper\rpc\transporter\GuzzleHttpTransporter;
use PHPUnit\Framework\TestCase;

class RpcClientIntegrationTest extends TestCase
{
}
```

- [ ] **Step 2: 添加 testGetOrderEndToEnd 测试方法**

```php
public function testGetOrderEndToEnd(): void
{
    // 1. Mock Guzzle ClientInterface，返回 JSON-RPC 响应
    $httpClient = $this->createMock(ClientInterface::class);
    $httpClient->method('send')->willReturn(
        new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'result' => [
                'order_id' => 'ORD-001',
                'status' => 'completed',
                'amount' => 99.99,
                'created_at' => '2024-01-15T10:00:00+00:00',
            ],
            'id' => 1,
        ]))
    );

    // 2. 构造完整调用链（注意：必须注册 HttpJsonRpcCodec）
    $transporter = new GuzzleHttpTransporter($httpClient);
    $handler = new DefaultRpcRequestHandler($transporter, new CodecRegistry([new HttpJsonRpcCodec()]));
    $executorFactory = new RpcExecutorFactory($handler, [], new RpcRequestFactory());
    $proxyGenerator = new ProxyGenerator($executorFactory);
    $generated = $proxyGenerator->generate(\kuiper\rpc\client\tests\fixtures\OrderServiceInterface::class);

    // 3. eval 代理类代码并实例化
    eval('?>' . $generated->getCode());
    $proxy = new $generated->getClassName()($executorFactory);
    $result = $proxy->getOrder('ORD-001');

    // 4. Assert
    $this->assertInstanceOf(\kuiper\rpc\client\tests\fixtures\Order::class, $result);
    $this->assertEquals('ORD-001', $result->orderId);
    $this->assertEquals('completed', $result->status);
    $this->assertEquals(99.99, $result->amount);
}
```

- [ ] **Step 3: 添加 testCreateOrderEndToEnd 测试方法**

```php
public function testCreateOrderEndToEnd(): void
{
    $createOrder = new \kuiper\rpc\client\tests\fixtures\CreateOrder('PROD-001', 2, 49.99);

    $httpClient = $this->createMock(ClientInterface::class);
    $httpClient->method('send')->willReturn(
        new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'result' => [12345],  // 注意：result 必须为数组，RpcResponse 期望 array 类型
            'id' => 1,
        ]))
    );

    $transporter = new GuzzleHttpTransporter($httpClient);
    $handler = new DefaultRpcRequestHandler($transporter, new CodecRegistry([new HttpJsonRpcCodec()]));
    $executorFactory = new RpcExecutorFactory($handler, [], new RpcRequestFactory());
    $proxyGenerator = new ProxyGenerator($executorFactory);
    $generated = $proxyGenerator->generate(\kuiper\rpc\client\tests\fixtures\OrderServiceInterface::class);

    eval('?>' . $generated->getCode());
    $proxy = new $generated->getClassName()($executorFactory);
    $result = $proxy->createOrder($createOrder);

    $this->assertEquals(12345, $result);
}
```

- [ ] **Step 4: 添加 testRpcErrorThrowsException 测试方法**

```php
public function testRpcErrorThrowsException(): void
{
    $httpClient = $this->createMock(ClientInterface::class);
    $httpClient->method('send')->willReturn(
        new Response(200, [], json_encode([
            'jsonrpc' => '2.0',
            'error' => [
                'code' => -32600,
                'message' => 'Invalid Request',
            ],
            'id' => 1,
        ]))
    );

    $transporter = new GuzzleHttpTransporter($httpClient);
    $handler = new DefaultRpcRequestHandler($transporter, new CodecRegistry([new HttpJsonRpcCodec()]));
    $executorFactory = new RpcExecutorFactory($handler, [], new RpcRequestFactory());
    $proxyGenerator = new ProxyGenerator($executorFactory);
    $generated = $proxyGenerator->generate(\kuiper\rpc\client\tests\fixtures\OrderServiceInterface::class);

    eval('?>' . $generated->getCode());
    $proxy = new $generated->getClassName()($executorFactory);

    $this->expectException(\kuiper\rpc\exception\RpcResponseException::class);
    $proxy->getOrder('ORD-001');
}
```

- [ ] **Step 5: 运行测试验证**

```bash
./vendor/bin/phpunit tests/rpc/client/RpcClientIntegrationTest.php -v
```

预期：三个测试全部通过

- [ ] **Step 6: 提交**

```bash
git add tests/rpc/client/RpcClientIntegrationTest.php
git commit -m "test: add RPC client end-to-end integration test

Cover ProxyGenerator -> RpcExecutorFactory -> DefaultRpcRequestHandler
-> GuzzleHttpTransporter -> CodecRegistry full call chain"
```

---

## 注意事项

- 测试类放在 `kuiper\rpc\client\tests` 命名空间，与同目录下的其他测试（如 `RpcExecutorTest`）保持一致
- Fixture 接口和模型放在 `kuiper\rpc\client\tests\fixtures` 命名空间
- `RpcRequestFactory` 在运行时从接口的 `#[RpcClient]` 属性读取 service/ns/version，因此 fixture 接口必须标记该属性
- `CodecRegistry` 必须显式注册 `HttpJsonRpcCodec`，默认构造不含任何 codec
- `RpcResponse` 构造函数期望 `$result` 为 `array`，`parseJsonRpcResponse` 中 `$data['result'] ?? []` 对 scalar 值会触发 TypeError。因此 mock 响应中 `result` 必须为数组格式
- JSON-RPC 错误响应中 `parseJsonRpcResponse` 会创建 `RpcResponseException` 并存入 `RpcResponse`，`RpcExecutor::execute()` 检测到 error 后会抛出该异常
