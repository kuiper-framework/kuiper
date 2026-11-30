# RPC Client DTO 序列化实现计划

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** 实现 RPC Client 中 DTO 参数的自动序列化（RpcRequestFactory）和返回值的自动反序列化（RpcExecutor）

**Architecture:** 通过注入 `SerializerInterface` 和 `ReflectionDocBlockFactoryInterface`，在 RpcRequestFactory 中对 DTO 参数调用 `normalize()`，在 RpcExecutor 中根据返回类型调用 `denormalize()`。

**Tech Stack:** kuiper\serializer\*, kuiper\reflection\*, PHPUnit

---

## 文件变更清单

| 操作 | 文件路径 |
|------|---------|
| 修改 | `src/rpc/client/RpcRequestFactory.php` |
| 修改 | `src/rpc/client/RpcExecutor.php` |
| 修改 | `src/rpc/client/RpcExecutorFactory.php` |
| 修改 | `tests/rpc/client/RpcClientIntegrationTest.php` |

---

## 任务列表

### Task 1: 修改 RpcRequestFactory — 添加参数序列化

**Files:**
- Modify: `src/rpc/client/RpcRequestFactory.php`

**依赖**: `kuiper/serializer/SerializerInterface`

**注意**: 当前 `RpcRequestFactory` 构造函数为空。新构造函数需要 `(SerializerInterface $serializer, ?ReflectionDocBlockFactoryInterface $reflectionDocBlockFactory = null)`。这会导致所有调用 `new RpcRequestFactory()` 的地方需要更新（测试文件和 RpcExecutorFactory）。

- [ ] **Step 1: 添加 use 语句**

在文件顶部添加：

```php
use kuiper\serializer\SerializerInterface;
use kuiper\reflection\ReflectionDocBlockFactoryInterface;
```

- [ ] **Step 2: 修改构造函数签名**

```php
public function __construct(
    private readonly SerializerInterface $serializer,
    private readonly ?ReflectionDocBlockFactoryInterface $reflectionDocBlockFactory = null,
) {
}
```

- [ ] **Step 3: 在 createRequest 中添加参数序列化**

在 `$rpcMethod = new RpcMethod(...)` 之前，添加：

```php
// 序列化 DTO 参数
$serializedArgs = [];
foreach ($args as $name => $value) {
    $serializedArgs[$name] = $this->serializeArgument($value);
}
```

将 `new RpcMethod($proxy, $serviceLocator, $method, $args)` 改为 `new RpcMethod($proxy, $serviceLocator, $method, $serializedArgs)`。

- [ ] **Step 4: 添加 serializeArgument 私有方法**

在 `getRpcClientAttribute` 方法之前或之后添加：

```php
private function serializeArgument(mixed $value): mixed
{
    // 标量和 null 直接返回
    if (null === $value || is_scalar($value) || is_array($value)) {
        return $value;
    }

    // 对象调用 Serializer::normalize
    return $this->serializer->normalize($value);
}
```

- [ ] **Step 5: 验证语法正确**

```bash
php -l src/rpc/client/RpcRequestFactory.php
```

- [ ] **Step 6: 运行现有测试确认不破坏**

```bash
./vendor/bin/phpunit tests/rpc/client/RpcExecutorTest.php tests/rpc/client/DefaultRpcRequestHandlerTest.php
```

预期：现有测试应该仍然通过（注意：可能因为构造函数签名变化而失败，需要修复测试调用）

- [ ] **Step 7: 提交**

```bash
git add src/rpc/client/RpcRequestFactory.php
git commit -m "feat(rpc): add DTO parameter serialization in RpcRequestFactory

Inject SerializerInterface and normalize DTO objects in createRequest"
```

---

### Task 2: 修改 RpcExecutor — 添加结果反序列化

**Files:**
- Modify: `src/rpc/client/RpcExecutor.php`

**依赖**: `kuiper/serializer/SerializerInterface`, `kuiper/reflection/ReflectionDocBlockFactoryInterface`, `kuiper/reflection/ReflectionType`, `kuiper/reflection/type/ArrayType`, `kuiper/reflection/type/CompositeType`

- [ ] **Step 1: 添加 use 语句**

```php
use kuiper\serializer\SerializerInterface;
use kuiper\serializer\Serializer;
use kuiper\reflection\ReflectionDocBlockFactoryInterface;
use kuiper\reflection\ReflectionType;
use kuiper\reflection\ReflectionTypeInterface;
use kuiper\reflection\type\ArrayType;
use kuiper\reflection\type\CompositeType;
```

- [ ] **Step 2: 修改构造函数签名**

在 `array $middlewares = []` 之后添加两个新参数：

```php
public function __construct(
    RequestHandlerInterface $requestHandler,
    RpcRequestInterface $request,
    array $middlewares = [],
    private readonly ?SerializerInterface $serializer = null,
    private readonly ?ReflectionDocBlockFactoryInterface $reflectionDocBlockFactory = null,
) {
    $this->middlewares = $middlewares;
}
```

- [ ] **Step 3: 修改 execute 方法**

将 `return $result[0] ?? null;` 改为：

```php
$value = $result[0] ?? null;
return $this->denormalizeResult($value);
```

- [ ] **Step 4: 添加 denormalizeResult 方法**

在 `execute()` 方法之后添加：

```php
private function denormalizeResult(mixed $value): mixed
{
    $returnType = $this->getReturnType();
    if (null === $returnType) {
        return $value;
    }

    // void / 伪类型 → 返回 null
    if ($returnType->isPseudo() || 'void' === $returnType->getName()) {
        return null;
    }

    // nullable 且值为 null → 返回 null
    if ($returnType->allowsNull() && null === $value) {
        return null;
    }

    // 标量类型 → 直接返回
    if ($returnType->isScalar()) {
        return $value;
    }

    // 数组类型 (Order[], int[]) → 反序列化每个元素
    if ($returnType->isArray()) {
        return $this->denormalizeArray($value, $returnType);
    }

    // 复合类型 (Order|null) → 逐类型尝试
    if ($returnType->isComposite()) {
        return $this->denormalizeComposite($value, $returnType);
    }

    // 类类型 → Serializer::denormalize
    if ($returnType->isClass()) {
        $serializer = $this->serializer ?? new Serializer();

        return $serializer->denormalize($value, $returnType->getName());
    }

    return $value;
}
```

- [ ] **Step 5: 添加 getReturnType 方法**

```php
private function getReturnType(): ?ReflectionTypeInterface
{
    $method = $this->request->getRpcMethod();
    $target = $method->getTarget();
    $methodName = $method->getMethodName();
    if (!$target || !is_object($target)) {
        return null;
    }

    $refClass = new \ReflectionClass($target);
    if (!$refClass->hasMethod($methodName)) {
        return null;
    }

    if ($this->reflectionDocBlockFactory) {
        return $this->reflectionDocBlockFactory
            ->createMethodDocBlock($refClass->getMethod($methodName))
            ->getReturnType();
    }

    // Fallback: 使用 PHP 原生反射
    $phpReturnType = $refClass->getMethod($methodName)->getReturnType();
    if (null === $phpReturnType) {
        return null;
    }

    return ReflectionType::fromPhpType($phpReturnType);
}
```

- [ ] **Step 6: 添加 denormalizeArray 方法**

```php
private function denormalizeArray(mixed $value, ReflectionTypeInterface $arrayType): array
{
    if (!is_array($value)) {
        return [];
    }
    // 支持 ArrayType (T[]) — 两者都满足 isArray()
    $elementType = $arrayType instanceof ArrayType
        ? $arrayType->getValueType()
        : ReflectionType::fromPhpType('mixed');
    $result = [];
    $serializer = $this->serializer ?? new Serializer();
    foreach ($value as $item) {
        $result[] = $elementType->isClass()
            ? $serializer->denormalize($item, $elementType->getName())
            : $item;
    }

    return $result;
}
```

- [ ] **Step 7: 添加 denormalizeComposite 方法**

```php
private function denormalizeComposite(mixed $value, CompositeType $compositeType): mixed
{
    $serializer = $this->serializer ?? new Serializer();
    foreach ($compositeType->getTypes() as $subType) {
        if ($subType->isNull() && null === $value) {
            return null;
        }
        if ($subType->isClass() && null !== $value) {
            return $serializer->denormalize($value, $subType->getName());
        }
        if ($subType->isScalar() && null !== $value) {
            return $value;
        }
    }

    return $value;
}
```

- [ ] **Step 8: 验证语法正确**

```bash
php -l src/rpc/client/RpcExecutor.php
```

- [ ] **Step 9: 运行现有测试**

```bash
./vendor/bin/phpunit tests/rpc/client/RpcExecutorTest.php
```

预期：现有测试应该仍然通过

- [ ] **Step 10: 提交**

```bash
git add src/rpc/client/RpcExecutor.php
git commit -m "feat(rpc): add DTO result deserialization in RpcExecutor

Inject SerializerInterface and ReflectionDocBlockFactoryInterface.
Based on return type, denormalize result to DTO objects."
```

---

### Task 3: 修改 RpcExecutorFactory — 传递依赖

**Files:**
- Modify: `src/rpc/client/RpcExecutorFactory.php`

**依赖**: `src/rpc/client/RpcRequestFactory.php` (已修改), `src/rpc/client/RpcExecutor.php` (已修改)

**注意**: `RpcRequestFactory` 的构造函数签名已变化，`new RpcRequestFactory()` 需要改为 `new RpcRequestFactory($serializer, $reflectionDocBlockFactory)`。

- [ ] **Step 1: 添加 use 语句**

```php
use kuiper\serializer\SerializerInterface;
use kuiper\serializer\Serializer;
use kuiper\reflection\ReflectionDocBlockFactoryInterface;
```

- [ ] **Step 2: 修改构造函数签名**

在 `$rpcRequestFactory` 之后添加两个新参数：

```php
public function __construct(
    RequestHandlerInterface $handler,
    array $middlewares = [],
    ?RpcRequestFactoryInterface $rpcRequestFactory = null,
    private readonly ?SerializerInterface $serializer = null,
    private readonly ?ReflectionDocBlockFactoryInterface $reflectionDocBlockFactory = null,
) {
}
```

- [ ] **Step 3: 修改 createExecutor 方法**

将方法体改为：

```php
public function createExecutor(object $proxy, string $method, array $args): RpcExecutorInterface
{
    $serializer = $this->serializer ?? new Serializer();

    $factory = $this->rpcRequestFactory
        ?? new RpcRequestFactory($serializer, $this->reflectionDocBlockFactory);

    return new RpcExecutor(
        $this->handler,
        $factory->createRequest($proxy, $method, $args),
        $this->middlewares,
        $serializer,
        $this->reflectionDocBlockFactory,
    );
}
```

- [ ] **Step 4: 验证语法正确**

```bash
php -l src/rpc/client/RpcExecutorFactory.php
```

- [ ] **Step 5: 运行现有测试**

```bash
./vendor/bin/phpunit tests/rpc/client/RpcExecutorTest.php tests/rpc/client/DefaultRpcRequestHandlerTest.php
```

预期：现有测试可能失败（因为 `RpcRequestFactory` 构造函数变化），需要先确保 Task 1 完成

- [ ] **Step 6: 提交**

```bash
git add src/rpc/client/RpcExecutorFactory.php
git commit -m "feat(rpc): inject Serializer and ReflectionDocBlockFactory in RpcExecutorFactory

Pass serializer and reflection factory to RpcRequestFactory and RpcExecutor"
```

---

### Task 4: 更新集成测试 — 验证 DTO 序列化与反序列化

**Files:**
- Modify: `tests/rpc/client/RpcClientIntegrationTest.php`

**依赖**: 所有上述任务已完成

**注意**: `RpcRequestFactory` 现在需要 `SerializerInterface` 参数。需要注入 `Serializer`。同时，测试需要验证：
1. DTO 参数（CreateOrder）被正确序列化为数组
2. 返回的 Order 数组被反序列化为 Order 对象（不再需要手动 `Order::fromArray`）

- [ ] **Step 1: 添加 Serializer import**

在 use 语句中添加：

```php
use kuiper\serializer\Serializer;
```

- [ ] **Step 2: 更新 testGetOrderEndToEnd 中的 $executorFactory 构造**

在 `$handler` 定义之后，添加 serializer 和新的 executorFactory：

```php
$serializer = new Serializer();
$executorFactory = new RpcExecutorFactory(
    $handler,
    [],
    null,  // rpcRequestFactory
    $serializer,
    null,   // reflectionDocBlockFactory
);
```

- [ ] **Step 3: 更新 testCreateOrderEndToEnd 中的 $executorFactory 构造**

同样添加 serializer 构造：

```php
$serializer = new Serializer();
$executorFactory = new RpcExecutorFactory(
    $handler,
    [],
    null,
    $serializer,
    null,
);
```

- [ ] **Step 4: 更新 testRpcErrorThrowsException 中的 $executorFactory 构造**

同样添加 serializer 构造：

```php
$serializer = new Serializer();
$executorFactory = new RpcExecutorFactory(
    $handler,
    [],
    null,
    $serializer,
    null,
);
```

- [ ] **Step 2: 修改 testGetOrderEndToEnd**

Mock 响应中的 result 仍然需要是数组格式（框架协议约定 `$result[0]` 取值）。但测试断言改为：验证返回的 Order 对象是否正确。

当前断言：
```php
$this->assertIsArray($result);
$order = Order::fromArray($result);
```

改为（框架现在应该自动反序列化为 Order）：
```php
$this->assertInstanceOf(\kuiper\rpc\client\tests\fixtures\Order::class, $result);
$this->assertEquals('ORD-001', $result->orderId);
$this->assertEquals('completed', $result->status);
$this->assertEquals(99.99, $result->amount);
```

如果自动反序列化成功，`$result` 应该是 `Order` 对象。

- [ ] **Step 3: 添加新的 testCreateOrderEndToEnd**

保持现有结构，但添加注释说明参数 DTO 被序列化：

```php
// $createOrder (CreateOrder DTO) 会被 RpcRequestFactory 序列化为数组
// 服务器返回的 [12345] 会被 RpcExecutor 反序列化为 int
$result = $proxy->createOrder($createOrder);
$this->assertEquals(12345, $result);
```

- [ ] **Step 4: 保持 testRpcErrorThrowsException 不变**

错误响应测试不需要变化。

- [ ] **Step 5: 运行测试验证**

```bash
./vendor/bin/phpunit tests/rpc/client/RpcClientIntegrationTest.php
```

预期：三个测试全部通过

- [ ] **Step 6: 提交**

```bash
git add tests/rpc/client/RpcClientIntegrationTest.php
git commit -m "test: verify DTO serialization and deserialization in RPC integration test

Inject Serializer into RpcExecutorFactory. Verify Order is auto-deserialized
and CreateOrder parameter is auto-serialized."
```

---

## 执行顺序

Task 1 → Task 2 → Task 3 → Task 4（必须按顺序执行，后面的任务依赖前面的）

## 注意事项

- `RpcRequestFactory` 构造函数变化后，所有直接调用 `new RpcRequestFactory()` 的地方都需要传入 `Serializer`
- `RpcExecutorFactory` 的新参数 `serializer` 和 `reflectionDocBlockFactory` 是可选的，使用 `?? new Serializer()` 作为默认值
- `denormalizeResult` 中的 `'void' === $returnType->getName()` 检查是针对 fallback 路径（PHP 原生反射可能返回字符串 'void'）
- `ReflectionDocBlockFactory` 需要通过 DI 容器注入，生产代码中不要依赖 `?? new Serializer()` 的默认值
