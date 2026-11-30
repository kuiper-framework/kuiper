# RPC Client DTO 序列化与反序列化设计方案

**日期**: 2026-03-31
**目标**: 实现 RPC Client 中 DTO 参数的自动序列化和返回值的自动反序列化

## 背景

当前 RPC Client 调用链路：

1. **ProxyGenerator** 根据接口生成代理类
2. **RpcRequestFactory** 构建 `RpcRequest`，参数直接传给 `RpcMethod`
3. **HttpJsonRpcCodec** 编码为 JSON-RPC 请求（`json_encode`）
4. **GuzzleHttpTransporter** 发送 HTTP 请求
5. **RpcExecutor::execute()** 返回 `$result[0] ?? null`（原始数组）

**问题**：
- 参数中的 DTO 对象（如 `CreateOrder`）没有被序列化，直接 `json_encode` 会得到不正确的 JSON
- 返回值是原始数组（如 `['order_id' => 'ORD-001', ...]`），没有反序列化为 DTO 对象（如 `Order`）

项目已有完整的 **Serializer** 模块（`normalize` + `denormalize`）和 **Reflection** 模块（类型解析），可以直接复用。

## 设计方案

### 整体架构

```
调用链:
Proxy.method(DTO参数)
  → RpcExecutorFactory.createExecutor(proxy, 'method', [dto])
    → RpcRequestFactory.createRequest()
      → 对 DTO 参数调用 Serializer::normalize() → arrays
      → 构建 RpcRequest (args 已序列化)
    → RpcExecutor(handler, request, middlewares, serializer)
  → RpcExecutor.execute()
    → Handler → Transporter → HTTP
    → $result = response.getResult()
    → 反射获取 methodReturnType (ReflectionDocBlockFactory)
    → 根据返回类型调用 Serializer::denormalize(result, type) → DTO
    → return dto
```

### 类型处理矩阵

| 返回类型 | 处理方式 |
|---------|---------|
| `void` | 返回 `null` |
| `?Order` (nullable class) | `null` 值返回 `null`，非 `null` 反序列化 |
| `Order` | `denormalize($value, Order::class)` |
| `int` / `string` / `bool` / `float` | 返回原始值 |
| `Order[]` | 遍历数组，元素是类则反序列化 |
| `array&lt;string, Order&gt;` (MapType) | 同上 |
| `Order\|null` (composite) | 逐类型尝试 |

### 修改的文件

| 文件 | 修改内容 |
|------|---------|
| `src/rpc/client/RpcRequestFactory.php` | 注入 SerializerInterface，对参数做 normalize |
| `src/rpc/client/RpcExecutor.php` | 注入 SerializerInterface + ReflectionDocBlockFactoryInterface，根据返回类型 denormalize |
| `src/rpc/client/RpcExecutorFactory.php` | 注入 SerializerInterface + ReflectionDocBlockFactoryInterface，传递给 RpcRequestFactory 和 RpcExecutor |
| `src/rpc/client/RpcRequestFactoryInterface.php` | 不修改（接口不能声明构造函数，文档说明） |
| `src/rpc/client/RpcRequestFactoryOptions.php` | 新建（可选），存放 requestFactory 的配置选项 |

## 详细设计

### 1. RpcRequestFactory — 参数序列化

```php
class RpcRequestFactory implements RpcRequestFactoryInterface
{
    public function __construct(
        private readonly SerializerInterface $serializer,
        private readonly ?ReflectionDocBlockFactoryInterface $reflectionDocBlockFactory = null,
    ) {
    }

    public function createRequest(object $proxy, string $method, array $args): RpcRequestInterface
    {
        $rpcClient = $this->getRpcClientAttribute($proxy);
        $serviceLocator = new ServiceLocatorImpl(
            $rpcClient->getService(),
            $rpcClient->getNs(),
            $rpcClient->getVersion()
        );

        // 序列化 DTO 参数
        $serializedArgs = [];
        foreach ($args as $name => $value) {
            $serializedArgs[$name] = $this->serializeArgument($value);
        }

        $rpcMethod = new RpcMethod($proxy, $serviceLocator, $method, $serializedArgs);
        $request = new RpcRequest($rpcMethod);

        $serialization = $rpcClient->getSerialization();
        if (!empty($serialization) && 'jsonrpc' !== $serialization) {
            $request = $request->withAttribute('serialization', $serialization);
        }

        return $request;
    }

    private function serializeArgument(mixed $value): mixed
    {
        // 标量和 null 直接返回
        if (null === $value || is_scalar($value) || is_array($value)) {
            return $value;
        }

        // 对象调用 Serializer::normalize
        return $this->serializer->normalize($value);
    }
}
```

### 2. RpcExecutor — 结果反序列化

```php
class RpcExecutor implements RpcExecutorInterface
{
    use MiddlewareSupport;

    public function __construct(
        RequestHandlerInterface $requestHandler,
        RpcRequestInterface $request,
        array $middlewares = [],
        private readonly ?SerializerInterface $serializer = null,
        private readonly ?ReflectionDocBlockFactoryInterface $reflectionDocBlockFactory = null,
    ) {
        $this->middlewares = $middlewares;
    }

    public function execute(): mixed
    {
        $response = $this->buildMiddlewareStack($this->requestHandler)->handle($this->request);

        $error = $response->getError();
        if (null !== $error) {
            throw $error;
        }

        $result = $response->getResult();
        $value = $result[0] ?? null;

        return $this->denormalizeResult($value);
    }

    private function denormalizeResult(mixed $value): mixed
    {
        $returnType = $this->getReturnType();
        if (null === $returnType) {
            return $value;
        }

        // void / 伪类型 → 返回 null
        // 注：VoidType::isPseudo() === true，但 fallback 路径可能返回 'void' 字符串，需额外检查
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

    private function denormalizeArray(mixed $value, ReflectionTypeInterface $arrayType): array
    {
        if (!is_array($value)) {
            return [];
        }
        // 支持 ArrayType (T[]) 和 MapType (array<K,V>) — 两者都满足 isArray()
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
}
```

### 3. RpcExecutorFactory — 依赖注入

```php
class RpcExecutorFactory implements RpcExecutorFactoryInterface
{
    public function __construct(
        private readonly RequestHandlerInterface $handler,
        private readonly array $middlewares = [],
        private readonly ?RpcRequestFactoryInterface $rpcRequestFactory = null,
        private readonly ?SerializerInterface $serializer = null,
        private readonly ?ReflectionDocBlockFactoryInterface $reflectionDocBlockFactory = null,
    ) {
    }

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
}
```

### 4. RpcRequestFactoryInterface — 接口说明

**注意**：PHP 接口不能声明构造函数。`RpcRequestFactoryInterface` 不修改接口签名，仅文档说明：

`RpcRequestFactory` 的构造函数 `(SerializerInterface, ?ReflectionDocBlockFactoryInterface)` 在实现类中声明。如果 DI 容器需要通过接口注入，需通过工厂模式或 `RpcRequestFactoryOptions` 配置。

## 边界情况处理

| 场景 | 处理方式 |
|------|---------|
| Serializer 未注入 | 使用 `new Serializer()` 默认实例 |
| ReflectionDocBlockFactory 未注入 | Fallback 到 PHP 原生 `ReflectionMethod::getReturnType()` |
| 返回类型无法解析 | `getReturnType()` 返回 `null`，`denormalizeResult` 直接返回原始值 |
| 反序列化失败 | `Serializer::denormalize` 抛异常，由上层处理 |
| 参数是空数组 | `serializeArgument` 直接返回原始数组 |
| 返回 `void` 类型 | `denormalizeResult` 返回 `null` |
| 数组类型中元素不是类 | 直接返回原始元素值 |

## 依赖关系

- `src/rpc/client/RpcRequestFactory` ← `kuiper/serializer/SerializerInterface`
- `src/rpc/client/RpcExecutor` ← `kuiper/serializer/SerializerInterface` + `kuiper/reflection/ReflectionDocBlockFactoryInterface`
- `src/rpc/client/RpcExecutorFactory` ← 以上两者
- `tests/rpc/client/RpcClientIntegrationTest.php` — 需要更新测试用例，验证 DTO 参数序列化和返回值反序列化
